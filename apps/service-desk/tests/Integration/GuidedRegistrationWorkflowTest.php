<?php

namespace Tests\Integration;

use App\Enums\StaffRole;
use App\Models\User;
use App\ServiceDesk\Devices;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use stdClass;

final class GuidedRegistrationWorkflowTest extends FileBackedSqliteTestCase
{
    private const string ROOT = 'https://localhost';
    private const string STATION = '01K00DE0000000000000000007';
    private const array VALUES = [
        'name' => '虚构访客',
        'phone' => '555-0100',
        'email' => null,
        'address' => null,
        'preferred_language' => 'zh-CN',
        'emergency_contact' => null,
        'consent_registration' => true,
        'consent_contact' => false,
    ];

    public function test_guided_submissions_are_versioned_and_preserve_the_source_response(): void
    {
        $started = $this->start();
        $body = [
            'origin' => 'guided',
            'type' => 'info_request',
            'action' => 'submit_registration',
            'values' => self::VALUES,
        ];
        $this->transition($started, 'approve')->assertConflict()->assertJsonPath('error.code', 'E-TRANSITION');
        $this
            ->respond($started, [...$body, 'values' => [...self::VALUES, 'consent_registration' => false]])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('values.consent_registration');
        $key = (string) Str::ulid();
        $this->respond($started, $body, $key)->assertOk()->assertJsonPath('screen.type', 'waiting');
        $this->respond($started, $body, $key)->assertConflict()->assertJsonPath('error.code', 'E-STALE-SCREEN');

        $review = $this->state($started);
        self::assertSame('under_review', $review['registration']['state']);
        self::assertSame(2, $review['registration']['revision']);
        self::assertSame(self::VALUES, $review['registration']['submission']);
        self::assertEquals(
            [
                'screen_id' => $started['kiosk']['screen']['screen_id'],
                'value' => [...$body, 'expected_revision' => 2],
            ],
            $review['response'],
        );

        $this->transition($review, 'request_correction', ['note' => '  '])->assertUnprocessable();
        $corrected = $this->transition($review, 'request_correction', [
            'note' => '核对联系电话。',
        ])->assertOk()->assertJsonPath('kiosk.screen.payload.prefill', self::VALUES)->assertJsonPath('kiosk.screen.payload.correction_note', '核对联系电话。')->json();
        $newValues = [...self::VALUES, 'phone' => '555-0111'];
        $this->respond($corrected, [...$body, 'values' => $newValues])->assertOk();
        $approved = $this
            ->transition($this->state($started), 'approve')
            ->assertOk()
            ->assertJsonPath('kiosk.screen.payload.values', $newValues)
            ->json();
        $this
            ->respond($approved, ['origin' => 'guided', 'type' => 'confirmation', 'action' => 'request_correction'])
            ->assertOk()
            ->assertJsonPath('screen.payload.correction_note', null)
            ->assertJsonPath('screen.payload.prefill', $newValues);
        self::assertSame(
            ['correction_requested', 'correction_requested'],
            DB::table('registration_submissions')->orderBy('version')->pluck('review_status')->all(),
        );
        self::assertSame(self::VALUES, json_decode(
            DB::table('registration_submissions')->where('version', 1)->value('data'),
            true,
        ));
        self::assertStringNotContainsString(
            self::VALUES['name'],
            (string) DB::table('audit_events')->pluck('changes')->implode(' '),
        );
    }

    public function test_resume_uses_a_fresh_screen_and_cancel_is_allowed_during_a_pause(): void
    {
        $started = $this->start();
        $id = $started['registration']['public_id'];
        $resume = self::ROOT . '/console/registrations/' . $id . '/resume';
        $this
            ->postJson($resume, self::expected($started))
            ->assertConflict()
            ->assertJsonPath('error.code', 'E-TRANSITION');
        $draft = self::ROOT . '/kiosk/screens/' . $started['kiosk']['screen']['screen_id'] . '/draft';
        $values = array_fill_keys(array_keys(self::VALUES), null);
        $draftInput = ['type' => 'info_request', 'origin' => 'guided', 'values' => $values, 'seq' => 2];
        $this->putJson($draft, $draftInput)->assertOk()->assertJsonPath('draft_seq', 2);
        $this->putJson($draft, $draftInput)->assertConflict()->assertJsonPath('error.code', 'E-DRAFT-SEQ');

        $session = self::ROOT . '/console/sessions/' . $started['session']['public_id'];
        $manual = ['type' => 'welcome', 'payload' => new stdClass(), 'reason' => null];
        $paused = $this
            ->postJson($session . '/screen', [...$manual, 'expected_revision' => 2])
            ->assertOk()
            ->assertJsonPath('registration.paused', true)
            ->json();
        $this
            ->postJson($resume, self::expected($started))
            ->assertConflict()
            ->assertJsonPath('error.code', 'E-STALE-REVISION');
        $resumed = $this
            ->postJson($resume, self::expected($paused))
            ->assertOk()
            ->assertJsonPath('registration.paused', false)
            ->assertJsonPath('kiosk.screen.payload', $started['kiosk']['screen']['payload'])
            ->assertJsonPath('kiosk.draft_seq', 0)
            ->json();
        self::assertNotSame($started['kiosk']['screen']['screen_id'], $resumed['kiosk']['screen']['screen_id']);
        $this
            ->putJson($draft, [...$draftInput, 'seq' => 3])
            ->assertConflict()
            ->assertJsonPath('error.code', 'E-STALE-SCREEN');

        $paused = $this
            ->postJson($session . '/screen', [...$manual, 'expected_revision' => $resumed['session']['revision']])
            ->assertOk()
            ->json();
        $this->transition($paused, 'cancel', ['cancel_reason' => ' '])->assertUnprocessable();
        $this->transition($paused, 'cancel', [
            'cancel_reason' => '虚构访客结束办理。',
        ])->assertOk()->assertJsonPath('registration', null)->assertJsonPath('kiosk.screen.type', 'welcome');
        self::assertDatabaseHas('registrations', ['public_id' => $id, 'state' => 'cancelled', 'paused' => 0]);
        $closed = $this->state($started);
        $closed['registration'] = [...$paused['registration'], 'revision' => $paused['registration']['revision'] + 1];
        $this->transition($closed, 'approve')->assertConflict()->assertJsonPath('error.code', 'E-TRANSITION');
    }

    public function test_staff_policies_precede_revision_and_guard_kiosk_writes(): void
    {
        $started = $this->start();
        $other = User::factory()->create();
        $admin = User::factory()->create(['role' => StaffRole::Admin]);
        $registration = $started['registration']['public_id'];
        $session = self::ROOT . '/console/sessions/' . $started['session']['public_id'];
        $documents = self::ROOT . '/console/registrations/' . $registration . '/documents';
        $this
            ->actingAs($other)
            ->postJson($session . '/registrations', [])
            ->assertNotFound();
        $this->getJson($documents)->assertNotFound();
        $this->transition($started, 'cancel', ['cancel_reason' => 'Sample request'])->assertNotFound();
        $this->actingAs($admin)->getJson($documents)->assertOk()->assertExactJson([]);
        $this->transition($started, 'cancel', [
            'expected_revision' => 1,
            'cancel_reason' => 'Sample request',
        ])->assertUnprocessable()->assertJsonValidationErrors('reason');
        $this->transition($started, 'cancel', [
            'reason' => 'Sample intervention',
            'cancel_reason' => 'Sample request',
        ])->assertOk();
        self::assertDatabaseHas('audit_events', [
            'subject_public_id' => $registration,
            'action' => 'registration.transition',
            'reason' => 'admin_intervention',
        ]);

        $staff = User::query()->where('role', StaffRole::Employee->value)->firstOrFail();
        $this->withCookie(Devices::COOKIE, '')->actingAs($staff);
        $body = [
            'origin' => 'guided',
            'type' => 'signature',
            'action' => 'sign',
            'document_public_id' => $registration,
            'sha256' => str_repeat('0', 64),
            'intent' => true,
            'signature_png' => 'aW5r',
        ];
        $this->respond($started, $body)->assertUnauthorized();
        $this->actingAs($admin);
        $this->respond($started, $body)->assertUnauthorized();
        self::assertDatabaseCount('signatures', 0);
    }

    public function test_document_prepare_releases_denied_guards_and_retains_stale_outcomes(): void
    {
        $started = $this->start();
        $id = $started['registration']['public_id'];
        $path = self::ROOT . '/console/registrations/' . $id . '/documents';
        $key = ['Idempotency-Key' => (string) Str::ulid()];
        $prepare = [...self::expected($started), 'submission_version' => 1];
        $this->postJson($path, $prepare)->assertUnprocessable()->assertJsonValidationErrors('Idempotency-Key');
        $this->postJson($path, $prepare, $key)->assertConflict()->assertJsonPath('error.code', 'E-TRANSITION');
        self::assertDatabaseCount('idempotency_keys', 0);
        $stale = [...$prepare, 'expected_registration_revision' => 2];
        $this->postJson($path, $stale, $key)->assertConflict()->assertJsonPath('error.code', 'E-STALE-REVISION');
        $this->postJson($path, $prepare, $key)->assertUnprocessable()->assertJsonPath('error.code', 'E-IDEMP-MISMATCH');
        $this
            ->postJson($path, $stale, $key)
            ->assertConflict()
            ->assertJsonPath('error.snapshot.registration.revision', 1);
        self::assertDatabaseCount('idempotency_keys', 1);
        self::assertDatabaseCount('agreement_documents', 0);
    }

    /** @return array<string, mixed> */
    private function start(): array
    {
        $token = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        DB::table('workstations')->insert([
            'public_id' => self::STATION,
            'name' => 'Sample counter',
            'generation_changed_at' => '2026-12-02 00:00:00',
            'paired_at' => '2026-12-02 00:00:00',
            'device_expires_at' => '2099-01-01 00:00:00',
            'device_token_hash' => hash('sha256', $token),
        ]);
        $this->actingAs(User::factory()->create())->withCredentials()->withCookie(Devices::COOKIE, $token);
        $session = $this
            ->postJson(self::ROOT . '/console/workstations/' . self::STATION . '/sessions', [
                'expected_generation' => 0,
            ])
            ->assertCreated()
            ->json('session.public_id');

        return $this
            ->postJson(self::ROOT . '/console/sessions/' . $session . '/registrations', [
                'expected_revision' => 1,
                'previous_registration_id' => null,
                'reason' => null,
            ])
            ->assertCreated()
            ->assertJsonPath('registration.state', 'collecting')
            ->json();
    }

    /** @param array<string, mixed> $state @param array<string, mixed> $data @return TestResponse<\Illuminate\Http\JsonResponse> */
    private function respond(array $state, array $data, ?string $key = null): TestResponse
    {
        return $this->postJson(
            self::ROOT . '/kiosk/screens/' . $state['kiosk']['screen']['screen_id'] . '/response',
            [
                ...$data,
                'expected_revision' => $state['session']['revision'],
            ],
            ['Idempotency-Key' => $key ?? (string) Str::ulid()],
        );
    }

    /** @param array<string, mixed> $state @param array<string, mixed> $extra @return TestResponse<\Illuminate\Http\JsonResponse> */
    private function transition(array $state, string $action, array $extra = []): TestResponse
    {
        return $this->postJson(self::ROOT
        . '/console/registrations/'
        . ($state['registration']['public_id'] ?? 'missing')
        . '/transition', [
            ...self::expected($state),
            'action' => $action,
            ...$extra,
        ]);
    }

    /** @param array<string, mixed> $state @return array<string, mixed> */
    private function state(array $state): array
    {
        return $this
            ->getJson(self::ROOT . '/console/sessions/' . $state['session']['public_id'] . '/state')
            ->assertOk()
            ->json();
    }

    /** @param array<string, mixed> $state @return array{expected_revision: int, expected_registration_revision: int, reason: null} */
    private static function expected(array $state): array
    {
        return [
            'expected_revision' => $state['session']['revision'],
            'expected_registration_revision' => $state['registration']['revision'] ?? 0,
            'reason' => null,
        ];
    }
}
