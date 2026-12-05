<?php

namespace Tests\Feature;

use App\Enums\StaffRole;
use App\Models\ServiceSession;
use App\Models\User;
use App\ServiceDesk\Devices;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Integration\FileBackedSqliteTestCase;

// @mago-expect lint:too-many-methods
final class ExternalHistoryTest extends FileBackedSqliteTestCase
{
    private const string ROOT = 'https://localhost';
    private const string MOCK_ORIGIN = 'https://mock.example.test';
    private const string TENANT_ORIGIN = 'https://example-temple.chmeetings.com';
    private const string STATION = '01K00DE0000000000000000001';
    private const string REGISTRATION = '01K00DE0000000000000000002';
    private const string DOCUMENT = '01K00DE0000000000000000003';
    private const string OLDER_DOCUMENT = '01K00DE0000000000000000004';

    public function test_external_launch_return_and_completion_are_single_events_scoped_to_the_current_screen(): void
    {
        $employee = User::factory()->create();
        $this->actingAs($employee);
        $session = $this->start(self::STATION, pair: true);
        $path = self::ROOT . '/console/sessions/' . $session;
        $this->installMock();

        $initial = $this
            ->postJson($path . '/screen', self::presentation('mock-form'))
            ->assertOk()
            ->assertJsonPath('kiosk.screen.payload.phase', 'ready')
            ->assertJsonPath('kiosk.screen.payload.mode', 'iframe')
            ->assertJsonMissingPath('kiosk.screen.payload.url')
            ->json('kiosk.screen');
        $screen = $initial['screen_id'];
        $kiosk = self::ROOT . '/kiosk/screens/' . $screen;
        $completion = ['expected_revision' => 2, 'reason' => null, 'screen_id' => $screen];

        $this
            ->postJson($path . '/external-completion', $completion)
            ->assertConflict()
            ->assertJsonPath('error.code', 'E-TRANSITION');
        $this
            ->postJson($kiosk . '/external-launch', ['expected_revision' => 2])
            ->assertUnauthorized()
            ->assertJsonPath('error.code', 'E-AUTH');
        $this->withCredentials();
        $this
            ->postJson(self::ROOT . '/kiosk/screens/' . self::REGISTRATION . '/external-launch', [
                'expected_revision' => 2,
            ])
            ->assertConflict()
            ->assertJsonPath('error.code', 'E-STALE-SCREEN')
            ->assertJsonPath('error.snapshot.screen.screen_id', $screen);
        $this
            ->postJson($kiosk . '/external-launch', ['expected_revision' => 1])
            ->assertConflict()
            ->assertJsonPath('error.code', 'E-STALE-REVISION');

        config(['tds.frame_origins' => 'https://other.example.test', 'tds.mock_form_origin' => null]);
        $this
            ->postJson($kiosk . '/external-launch', ['expected_revision' => 2])
            ->assertConflict()
            ->assertJsonPath('error.code', 'E-EXTERNAL-BLOCKED');
        config(['tds.frame_origins' => '', 'tds.mock_form_origin' => self::MOCK_ORIGIN]);
        $this
            ->postJson($kiosk . '/external-launch', ['expected_revision' => 2])
            ->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonPath('result', 'launch')
            ->assertJsonPath('mode', 'iframe')
            ->assertJsonPath('state.screen.payload.mode', 'iframe')
            ->assertJsonPath('url', self::MOCK_ORIGIN . '/mock-form')
            ->assertJsonPath('state.revision', 3)
            ->assertJsonMissingPath('state.screen.launch_consumed_at');
        $this
            ->getJson(self::ROOT . '/kiosk/state')
            ->assertOk()
            ->assertJsonPath('screen.payload.phase', 'return_pending')
            ->assertJsonMissingPath('screen.payload.url');
        $this
            ->postJson($kiosk . '/external-launch', ['expected_revision' => 2])
            ->assertConflict()
            ->assertJsonPath('error.code', 'E-STALE-REVISION');
        $this
            ->postJson($kiosk . '/external-launch', ['expected_revision' => 3])
            ->assertOk()
            ->assertJsonPath('result', 'return_pending')
            ->assertJsonMissingPath('url');

        $this
            ->actingAs(User::factory()->create())
            ->postJson($path . '/external-completion', $completion)
            ->assertNotFound()
            ->assertJsonMissingPath('error.snapshot');
        $this
            ->actingAs(User::factory()->create(['role' => StaffRole::Admin]))
            ->postJson($path . '/external-completion', [...$completion, 'expected_revision' => 3])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('reason');
        $this
            ->postJson($path . '/external-completion', [
                ...$completion,
                'expected_revision' => 3,
                'reason' => 'Fictional demo assistance',
            ])
            ->assertOk()
            ->assertJsonPath('kiosk.revision', 4)
            ->assertJsonPath('kiosk.screen.payload.return_requested', false);
        $this
            ->actingAs($employee)
            ->postJson($path . '/external-completion', [...$completion, 'expected_revision' => 4])
            ->assertOk()
            ->assertJsonPath('kiosk.revision', 4);

        $this
            ->postJson($kiosk . '/external-return-request', ['expected_revision' => 3])
            ->assertConflict()
            ->assertJsonPath('error.code', 'E-STALE-REVISION');
        $this
            ->postJson($kiosk . '/external-return-request', ['expected_revision' => 4])
            ->assertOk()
            ->assertJsonPath('revision', 5)
            ->assertJsonPath('screen.payload.return_requested', true);
        $this
            ->postJson($kiosk . '/external-return-request', ['expected_revision' => 5])
            ->assertOk()
            ->assertJsonPath('revision', 5);
        $this
            ->postJson($path . '/screen', self::presentation('mock-form', 5))
            ->assertOk()
            ->assertJsonPath('kiosk.screen.payload.phase', 'ready');
        $this
            ->postJson($kiosk . '/external-return-request', ['expected_revision' => 6])
            ->assertConflict()
            ->assertJsonPath('error.code', 'E-STALE-SCREEN');
        self::assertSame(
            ['external.launched', 'external.completed', 'external.return_requested'],
            DB::table('session_events')->where('type', 'like', 'external.%')->orderBy('seq')->pluck('type')->all(),
        );
        self::assertDatabaseHas('audit_events', ['action' => 'external.completed', 'reason' => 'admin_intervention']);
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function test_legacy_screens_use_iframe_state_and_never_reveal_a_launch_url(bool $consumed): void
    {
        $this->actingAs(User::factory()->create(['role' => StaffRole::Admin]));
        $session = $this->start(self::STATION, pair: true);
        $path = self::ROOT . '/console/sessions/' . $session;
        $this->installMock();
        $app = DB::table('external_apps')->where('key', 'mock-form');
        $app->update(['mode' => 'top_level']);
        $this
            ->postJson($path . '/screen', self::presentation('mock-form'))
            ->assertConflict()
            ->assertJsonPath('error.code', 'E-EXTERNAL-BLOCKED');
        $app->update(['mode' => 'iframe', 'status' => 'blocked']);
        $this
            ->postJson($path . '/screen', self::presentation('mock-form'))
            ->assertConflict()
            ->assertJsonPath('error.code', 'E-EXTERNAL-BLOCKED');

        $settings = self::ROOT . '/console/external-apps/mock-form';
        $this->patchJson($settings, ['status' => 'active'])->assertStatus(303);
        $screen = $this
            ->postJson($path . '/screen', self::presentation('mock-form'))
            ->assertOk()
            ->json('kiosk.screen.screen_id');

        // Simulate a persisted screen from before the data migration for an app that has since been reactivated.
        $saved = ServiceSession::query()->where('public_id', $session)->firstOrFail();
        $snapshot = $saved->screen;
        $snapshot->payload->mode = 'top_level';
        $snapshot->launch_consumed_at = $consumed ? '2026-12-03 00:00:00' : null;
        $saved->screen = $snapshot;
        $saved->save();

        $kiosk = self::ROOT . '/kiosk/screens/' . $screen;
        $this->withCredentials();
        $phase = $consumed ? 'return_pending' : 'ready';
        $this
            ->getJson(self::ROOT . '/kiosk/state')
            ->assertOk()
            ->assertJsonPath('screen.payload.mode', 'iframe')
            ->assertJsonPath('screen.payload.phase', $phase)
            ->assertJsonMissingPath('screen.payload.url');
        $this
            ->getJson($path . '/state')
            ->assertOk()
            ->assertJsonPath('kiosk.screen.payload.mode', 'iframe')
            ->assertJsonPath('kiosk.screen.payload.phase', $phase);
        $launch = $this->postJson($kiosk . '/external-launch', ['expected_revision' => 2])->assertJsonMissingPath(
            'url',
        );
        if ($consumed) {
            $launch->assertOk()->assertJsonPath('result', 'return_pending');
        } else {
            $launch->assertConflict()->assertJsonPath('error.code', 'E-EXTERNAL-BLOCKED');
        }
        $this
            ->postJson($kiosk . '/external-return-request', ['expected_revision' => 2])
            ->assertOk()
            ->assertJsonPath('screen.payload.mode', 'iframe')
            ->assertJsonPath('screen.payload.return_requested', true);
        self::assertDatabaseMissing('session_events', ['type' => 'external.launched']);
    }

    public function test_external_settings_validate_roles_addresses_and_sanitized_audit(): void
    {
        $path = self::ROOT . '/console/external-apps';
        $this->installMock();
        $create = [
            'key' => 'sample-app',
            'names' => ['zh' => '示例', 'en' => 'Sample'],
            'url' => self::MOCK_ORIGIN . ':443/sample',
            'origin' => self::MOCK_ORIGIN,
            'mode' => 'iframe',
            'status' => 'active',
            'note' => null,
        ];
        $this->getJson($path)->assertUnauthorized();
        $this
            ->actingAs(User::factory()->create())
            ->get($path)
            ->assertInertia(
                static fn(Assert $page) => $page
                    ->component('External/Settings')
                    ->missing('apps.0.url')
                    ->missing('apps.0.origin'),
            );
        $this->postJson($path, $create)->assertForbidden();
        $this->patchJson($path . '/mock-form', ['status' => 'blocked'])->assertForbidden();

        $this->actingAs(User::factory()->create(['role' => StaffRole::Admin]));
        $this
            ->postJson($path, [...$create, 'mode' => 'top_level'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('mode');
        foreach ([
            ['url' => 'https://user@mock.example.test/sample'],
            ['url' => self::MOCK_ORIGIN . '/sample#test'],
        ] as $address) {
            $this->postJson($path, [...$create, ...$address])->assertUnprocessable()->assertJsonValidationErrors('url');
        }
        $this
            ->postJson($path, [...$create, 'origin' => 'https://other.example.test'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('origin');
        foreach ([
            ['url' => 'http://mock.example.test/sample', 'origin' => 'http://mock.example.test'],
            ['url' => self::ROOT . '/kiosk', 'origin' => self::ROOT],
        ] as $address) {
            $this
                ->postJson($path, [...$create, ...$address])
                ->assertConflict()
                ->assertJsonPath('error.code', 'E-EXTERNAL-BLOCKED');
        }
        config(['tds.frame_origins' => self::ROOT . ',https://other.example.test', 'tds.mock_form_origin' => null]);
        $this->postJson($path, $create)->assertConflict()->assertJsonPath('error.code', 'E-EXTERNAL-BLOCKED');
        config(['tds.frame_origins' => self::MOCK_ORIGIN . ',' . self::ROOT]);
        $this->get(self::ROOT . '/kiosk')->assertHeaderMissing('Content-Security-Policy-Report-Only')->assertHeader(
            'Referrer-Policy',
            'no-referrer',
        );
        $this->postJson($path, $create)->assertStatus(303)->assertRedirect(route('desk.external.index'));
        $this->postJson($path, $create)->assertUnprocessable()->assertJsonValidationErrors('key');
        $this
            ->patchJson($path . '/sample-app', ['mode' => 'top_level'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('mode');
        $this
            ->patchJson($path . '/sample-app', ['url' => 'https://other.example.test/sample'])
            ->assertConflict()
            ->assertJsonPath('error.code', 'E-EXTERNAL-BLOCKED');
        $this->patchJson($path . '/sample-app', ['view_only' => true])->assertUnprocessable();
        $appId = DB::table('external_apps')->where('key', 'sample-app')->value('public_id');
        self::assertTrue(Str::isUlid($appId));
        $this->patchJson($path . '/sample-app', [
            'mode' => 'iframe',
            'status' => 'blocked',
            'note' => 'Fictional private configuration note',
        ])->assertStatus(303);
        self::assertSame($appId, DB::table('external_apps')->where('key', 'sample-app')->value('public_id'));
        $audit = DB::table('audit_events')->orderBy('id')->get();
        self::assertSame(['external_app.create', 'external_app.update'], $audit->pluck('action')->all());
        foreach ($audit as $event) {
            self::assertSame('external_app', $event->subject_type);
            self::assertSame($appId, $event->subject_public_id);
            self::assertSame('{}', $event->changes);
            self::assertNull($event->reason);
        }
    }

    #[TestWith(['chmeetings', 'https://chmeetings.com'])]
    #[TestWith(['another-form', self::TENANT_ORIGIN])]
    #[TestWith(['mock-form', 'https://deep.example-temple.chmeetings.com'])]
    public function test_chmeetings_entries_launch_view_only_without_an_exact_allowlist(
        string $key,
        string $origin,
    ): void {
        $url = $origin . ':443/fixture/deep/link?fictional=1';
        config(['tds.frame_origins' => '']);
        $this->actingAs(User::factory()->create(['role' => StaffRole::Admin]));
        $this->appRow('chmeetings-test', null, null, 'active');
        $settings = self::ROOT . '/console/external-apps';
        if ($key === 'chmeetings') {
            $this->patchJson($settings . '/' . $key, ['url' => $url, 'status' => 'active'])->assertStatus(303);
        } else {
            $this->postJson($settings, [
                'key' => $key,
                'names' => ['zh' => '示例', 'en' => 'Fixture'],
                'url' => $url,
                'mode' => 'iframe',
                'status' => 'active',
                'note' => null,
            ])->assertStatus(303);
        }
        $this->patchJson($settings . '/chmeetings-test', ['status' => 'active'])->assertNotFound();
        self::assertDatabaseHas('external_apps', ['key' => $key, 'url' => $url, 'origin' => $origin]);

        $path = self::ROOT . '/console/sessions/' . $this->start(self::STATION, pair: true);
        $this
            ->postJson($path . '/screen', self::presentation('chmeetings-test'))
            ->assertConflict()
            ->assertJsonPath('error.code', 'E-EXTERNAL-BLOCKED');
        $screen = $this
            ->postJson($path . '/screen', self::presentation($key))
            ->assertOk()
            ->assertDontSee('fictional=1')
            ->assertJsonPath('kiosk.screen.payload.banner.zh', '演示用途：请勿提交')
            ->assertJsonPath('kiosk.screen.payload.banner.en', 'Demo only. Do not submit.')
            ->json('kiosk.screen.screen_id');

        $launch = self::ROOT . '/kiosk/screens/' . $screen . '/external-launch';
        $this->withCredentials();
        DB::table('external_apps')->where('key', $key)->update(['origin' => 'https://other.example.test']);
        $this
            ->postJson($launch, ['expected_revision' => 2])
            ->assertConflict()
            ->assertJsonPath('error.code', 'E-EXTERNAL-BLOCKED');
        DB::table('external_apps')->where('key', $key)->update(['origin' => $origin]);
        $this
            ->postJson($launch, ['expected_revision' => 2])
            ->assertOk()
            ->assertJsonPath('mode', 'iframe')
            ->assertJsonPath('url', $url);
        $this
            ->postJson($path . '/external-completion', [
                'expected_revision' => 3,
                'reason' => null,
                'screen_id' => $screen,
            ])
            ->assertConflict()
            ->assertJsonPath('error.code', 'E-TRANSITION');
    }

    public function test_history_scope_and_filters_preserve_typed_timeline_and_superseded_documents(): void
    {
        $employee = User::factory()->create();
        $this->actingAs($employee);
        $id = $this->start(self::STATION);
        $this->installDocuments($id);
        $this->postJson(self::ROOT . '/console/sessions/' . $id . '/end', [
            'expected_revision' => 1,
            'reason' => null,
        ])->assertOk();

        $other = User::factory()->create();
        $this->actingAs($other);
        $foreign = $this->start(strtoupper((string) Str::ulid()));
        $path = self::ROOT . '/console/sessions';
        $this->get($path)->assertInertia(
            static fn(Assert $page) => $page
                ->component('History/Index')
                ->where('total', 1)
                ->where('items.0.public_id', $foreign)
                ->where('workstations.0.name', 'Fictional counter'),
        );
        $this->getJson($path . '/' . $id . '?sort=unknown')->assertNotFound();
        $this->getJson($path . '/' . $id . '/draft')->assertNotFound();
        $this
            ->actingAs($employee)
            ->get($path . '?filter[status]=ended&filter[workstation_id]=' . self::STATION)
            ->assertInertia(static fn(Assert $page) => $page->where('total', 1)->where('items.0.public_id', $id));
        $this->getJson($path . '?filter[other]=unsafe')->assertUnprocessable();
        $this->getJson($path . '?unexpected=1')->assertUnprocessable();
        $this->getJson($path . '?per_page=101')->assertUnprocessable();
        $this->get($path . '?per_page=101')->assertUnprocessable();
        $this->getJson($path . '/' . $id . '?filter[type]=unknown')->assertUnprocessable();

        $this->actingAs(User::factory()->create(['role' => StaffRole::Admin]));
        $this->get($path . '?per_page=1&page=2&sort=status')->assertInertia(
            static fn(Assert $page) => $page
                ->where('total', 2)
                ->where('page', 2)
                ->where('per_page', 1)
                ->where('items.0.public_id', $id),
        );
        $this->get($path . '/' . $id . '?filter[type]=session.ended&sort=seq')->assertInertia(
            static fn(Assert $page) => $page
                ->component('History/Show')
                ->where('state.session.status', 'ended')
                ->where('timeline.total', 1)
                ->where('timeline.items.0.type', 'session.ended')
                ->where('timeline.items.0.data', ['generation' => 1, 'reason_code' => null])
                ->where('documents.0.document_public_id', self::DOCUMENT)
                ->where('documents.0.slots', ['reviewed_pdf'])
                ->where('documents.1.status', 'superseded')
                ->missing('documents.0.reviewed_pdf_path'),
        );
        $this
            ->getJson($path . '/' . $id . '/draft')
            ->assertOk()
            ->assertJsonPath('draft_seq', 0);
        $this->get(self::ROOT . '/dashboard')->assertInertia(static fn(Assert $page) => $page->component('Console'));
    }

    #[TestWith(['end', 'session.ended', 'ended'])]
    #[TestWith(['reset', 'workstation.reset', 'reset'])]
    #[TestWith(['takeover', 'session.takeover', 'takeover'])]
    public function test_closure_reasons_are_readable_only_in_authorized_timeline_and_keep_audit_codes(
        string $action,
        string $event,
        string $closure,
    ): void {
        $employee = User::factory()->create();
        $admin = User::factory()->create(['role' => StaffRole::Admin]);
        $this->actingAs($employee)->withCredentials();
        $id = $this->start(self::STATION, pair: true);
        $session = self::ROOT . '/console/sessions/' . $id;
        $url = $action === 'end'
            ? $session . '/end'
            : self::ROOT . '/console/workstations/' . self::STATION . '/' . $action;
        $query = '?filter[type]=' . $event;
        $reason = 'Sample intervention for protected history';
        $expected = $action === 'end'
            ? ['expected_revision' => 1]
            : ['expected_generation' => 1, 'expected_revision' => 1];
        $this
            ->actingAs($admin)
            ->postJson($url, $expected + ['reason' => str_repeat('样', 501)])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('reason');
        $this->postJson($url, $expected + ['reason' => null])->assertUnprocessable();
        $this->postJson($url, $expected + ['reason' => $reason])->assertStatus($action === 'takeover' ? 201 : 200);
        $this
            ->getJson($session . '/state')
            ->assertOk()
            ->assertJsonPath('session.end_reason', $closure)
            ->assertDontSee($reason);
        foreach ([$admin, $employee] as $staff) {
            $this
                ->actingAs($staff)
                ->get($session . $query)
                ->assertInertia(
                    static fn(Assert $p) => $p
                        ->where('timeline.total', 1)
                        ->where('timeline.items.0.data.reason', $reason)
                        ->where('timeline.items.0.data.reason_code', 'admin_intervention'),
                );
        }
        $this
            ->actingAs(User::factory()->create())
            ->getJson($session . $query)
            ->assertNotFound()
            ->assertDontSee($reason);
        $this
            ->getJson(self::ROOT . '/kiosk/state')
            ->assertOk()
            ->assertDontSee($reason);
        $auditAction = $action === 'end' ? 'session.end' : $event;
        self::assertDatabaseHas('audit_events', ['action' => $auditAction, 'reason' => 'admin_intervention']);
        self::assertStringNotContainsString($reason, DB::table('audit_events')->get()->toJson());
    }

    private function start(string $station, bool $pair = false): string
    {
        $row = [
            'public_id' => $station,
            'name' => 'Fictional counter',
            'generation_changed_at' => '2026-12-02 00:00:00',
        ];
        if ($pair) {
            $token = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
            $row += [
                'device_token_hash' => hash('sha256', $token),
                'paired_at' => '2026-12-02 00:00:00',
                'device_expires_at' => '2099-01-01 00:00:00',
            ];
            $this->withCookie(Devices::COOKIE, $token);
        }
        DB::table('workstations')->insert($row);

        return $this
            ->postJson(self::ROOT . '/console/workstations/' . $station . '/sessions', ['expected_generation' => 0])
            ->assertCreated()
            ->json('session.public_id');
    }

    private function installMock(): void
    {
        config([
            'tds.demo' => true,
            'tds.mock_form_origin' => self::MOCK_ORIGIN,
            'tds.frame_origins' => self::MOCK_ORIGIN,
        ]);
        $this->appRow('mock-form', null, null, 'active');
    }

    private function appRow(string $key, ?string $url, ?string $origin, string $status): void
    {
        DB::table('external_apps')->insert([
            'key' => $key,
            'public_id' => strtoupper((string) Str::ulid()),
            'name_zh' => '虚构表单',
            'name_en' => 'Fictional form',
            'url' => $url,
            'origin' => $origin,
            'mode' => 'iframe',
            'status' => $status,
        ]);
    }

    /** @return array<string, mixed> */
    private static function presentation(string $key, int $revision = 1): array
    {
        return [
            'type' => 'external_app',
            'payload' => ['app_key' => $key],
            'expected_revision' => $revision,
            'reason' => null,
        ];
    }

    private function installDocuments(string $session): void
    {
        $registration = DB::table('registrations')->insertGetId([
            'public_id' => self::REGISTRATION,
            'session_id' => DB::table('service_sessions')->where('public_id', $session)->value('id'),
            'state' => 'cancelled',
            'revision' => 1,
            'created_at' => '2026-12-02 00:00:00',
            'ended_at' => '2026-12-02 00:00:00',
        ]);
        DB::table('registration_submissions')->insert([
            'registration_id' => $registration,
            'version' => 1,
            'data' => '{}',
            'review_status' => 'confirmed',
            'submitted_at' => '2026-12-02 00:00:00',
        ]);
        $attributes = [
            'registration_id' => $registration,
            'submission_version' => 1,
            'reviewed_pages' => 1,
            'reviewed_sha256' => hash('sha256', 'Fictional agreement'),
            'status' => 'superseded',
        ];
        DB::table('agreement_documents')->insert([
            [
                ...$attributes,
                'public_id' => self::OLDER_DOCUMENT,
                'version' => 1,
                'reviewed_pdf_path' => 'fixtures/older.pdf',
                'prepared_at' => '2026-12-02 00:00:00',
            ],
            [
                ...$attributes,
                'public_id' => self::DOCUMENT,
                'version' => 2,
                'reviewed_pdf_path' => 'fixtures/newer.pdf',
                'prepared_at' => '2026-12-02 00:00:01',
            ],
        ]);
    }
}
