<?php

namespace Tests\Integration;

use App\Enums\StaffRole;
use App\Models\User;
use App\ServiceDesk\Devices;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use stdClass;

final class ServiceDeskGuidedProtocolTest extends FileBackedSqliteTestCase
{
    private const string ROOT = 'https://localhost';
    private const string STATION = '01K00DE0000000000000000001';
    private const string SCREEN = '01K00DE0000000000000000002';
    private const string REGISTRATION = '01K00DE0000000000000000003';
    private const string DOC = '01K00DE0000000000000000004';

    /** @return list<array{string}> */
    public static function closeActions(): array
    {
        return [['end'], ['reset']];
    }

    #[DataProvider('closeActions')]
    public function test_manual_interruption_preserves_once_and_close_cancels_open_guided_registration(
        string $action,
    ): void {
        [$staff, $sessionId] = $this->open();
        $document = $this->guidedDocument($sessionId);
        $console = self::ROOT . '/console/sessions/' . $sessionId;
        $file = self::ROOT . '/kiosk/documents/' . self::DOC . '/files/reviewed_pdf?generation=1';
        $input = [
            'origin' => 'guided',
            'type' => 'document',
            'action' => 'acknowledge_review',
            'expected_revision' => 1,
            'document_public_id' => self::DOC,
            'sha256' => $document['sha256'],
            'last_page' => 1,
        ];
        $response = self::ROOT . '/kiosk/screens/' . self::SCREEN . '/response';
        $key = ['Idempotency-Key' => '01K00DE0000000000000000005'];
        self::assertSame('%PDF', $this->get($file, ['Range' => 'bytes=0-3'])->assertStatus(206)->streamedContent());
        $this->get(str_replace('reviewed_pdf', 'signature', $file))->assertNotFound();
        $this->get($console . '/assets/reviewed_pdf')->assertNotFound();
        $this->postJson($response, $input)->assertUnprocessable()->assertJsonValidationErrors('Idempotency-Key');
        $this
            ->postJson($response, [...$input, 'last_page' => 2], $key)
            ->assertConflict()
            ->assertJsonPath('error.code', 'E-REVIEW-STALE');
        $this
            ->postJson($response, [...$input, 'last_page' => 2], $key)
            ->assertConflict()
            ->assertJsonPath('error.code', 'E-REVIEW-STALE');
        $this
            ->postJson($response, $input, $key)
            ->assertUnprocessable()
            ->assertJsonPath('error.code', 'E-IDEMP-MISMATCH');
        self::assertDatabaseCount('idempotency_keys', 1);

        $this
            ->actingAs(User::factory()->create(['role' => StaffRole::Admin]))
            ->postJson($console . '/screen', [
                'expected_revision' => 1,
                'reason' => ' ',
                'type' => 'welcome',
                'payload' => new stdClass(),
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('reason');
        $this
            ->postJson($console . '/screen', [
                'expected_revision' => 1,
                'reason' => 'Sample intervention',
                'type' => 'waiting',
                'payload' => ['message' => null],
            ])
            ->assertOk()
            ->assertJsonPath('registration.paused', true)
            ->assertJsonPath('registration.revision', 2);
        $this->get($file)->assertNotFound();
        $this
            ->actingAs($staff)
            ->postJson($console . '/screen', [
                'expected_revision' => 2,
                'reason' => null,
                'type' => 'welcome',
                'payload' => new stdClass(),
            ])
            ->assertOk()
            ->assertJsonPath('registration.revision', 2)
            ->assertJsonPath('kiosk.revision', 3);
        $paused = DB::table('registrations')->value('paused_payload');
        self::assertSame(
            ['type' => 'document', 'payload' => ['document' => $document, 'documents' => [self::DOC]]],
            json_decode($paused, true, flags: JSON_THROW_ON_ERROR),
        );

        $url = $action === 'end' ? $console . '/end' : self::ROOT . '/console/workstations/' . self::STATION . '/reset';
        $close = $action === 'end' ? [] : ['expected_generation' => 1];
        $this->postJson($url, [...$close, 'expected_revision' => 2, 'reason' => null])->assertConflict();
        self::assertDatabaseHas('agreement_documents', ['public_id' => self::DOC, 'status' => 'prepared']);
        $this
            ->postJson($url, [...$close, 'expected_revision' => 3, 'reason' => null])
            ->assertOk()
            ->assertJsonPath('kiosk.generation', 2);
        self::assertDatabaseHas('registrations', [
            'state' => 'cancelled',
            'paused' => 0,
            'paused_payload' => null,
            'revision' => 3,
        ]);
        self::assertDatabaseHas('agreement_documents', ['public_id' => self::DOC, 'status' => 'superseded']);
        self::assertDatabaseHas('agreement_documents', ['version' => 1, 'status' => 'signed_superseded']);
    }

    public function test_external_presentation_requires_registered_and_allowed_origins_without_exposing_the_url(): void
    {
        [, $sessionId] = $this->open();
        $url = self::ROOT . '/console/sessions/' . $sessionId . '/screen';
        $input = [
            'expected_revision' => 1,
            'reason' => null,
            'type' => 'external_app',
            'payload' => ['app_key' => 'mock-form'],
        ];
        $this->postJson($url, $input)->assertConflict()->assertJsonPath('error.code', 'E-EXTERNAL-BLOCKED');
        DB::table('external_apps')->insert([
            'key' => 'mock-form',
            'public_id' => self::DOC,
            'name_zh' => '演示外部表单',
            'name_en' => 'Sample external form',
            'mode' => 'iframe',
            'status' => 'active',
            'url' => 'https://mock.example.invalid:443/form',
            'origin' => 'https://mock.example.invalid',
        ]);
        config(['tds.frame_origins' => 'https://other.example.invalid']);
        $this->postJson($url, $input)->assertConflict()->assertJsonPath('error.code', 'E-EXTERNAL-BLOCKED');
        config(['tds.frame_origins' => 'https://mock.example.invalid']);
        $result = $this
            ->postJson($url, $input)
            ->assertOk()
            ->assertJsonPath('kiosk.screen.payload', [
                'app_key' => 'mock-form',
                'names' => ['zh' => '演示外部表单', 'en' => 'Sample external form'],
                'mode' => 'iframe',
                'banner' => null,
                'phase' => 'ready',
                'return_requested' => false,
            ]);
        self::assertStringNotContainsString('example.invalid', $result->getContent());
        self::assertStringNotContainsString('launch_consumed_at', $result->getContent());
        $this->getJson(self::ROOT . '/kiosk/state')->assertJsonPath(
            'screen.payload',
            $result->json('kiosk.screen.payload'),
        );
        $stored = json_decode(DB::table('service_sessions')->value('screen'), true, flags: JSON_THROW_ON_ERROR);
        self::assertArrayHasKey('launch_consumed_at', $stored);
        self::assertArrayHasKey('return_requested_at', $stored);
        self::assertArrayHasKey('external_completed_at', $stored);
        self::assertNull($stored['launch_consumed_at']);
    }

    public function test_owner_and_admin_can_download_historical_slots_after_signed_cancellation(): void
    {
        [$owner, $sessionId] = $this->open();
        $this->guidedDocument($sessionId);
        $registration = DB::table('registrations')->where('public_id', self::REGISTRATION)->first();
        self::assertNotNull($registration);
        $active = DB::table('service_sessions')->where('public_id', $sessionId)->first();
        self::assertNotNull($active);
        $old = DB::table('agreement_documents')->where('public_id', self::SCREEN)->first();
        self::assertNotNull($old);

        $sample = '%PDF fictional reviewed agreement';
        $ink = 'fictional PNG slot bytes';
        $pdfName = hash('sha256', $sample) . '.pdf';
        $reviewed = 'pdf/' . Str::uuid() . '/' . self::SCREEN . '/' . $pdfName;
        $signedDirectory = 'pdf/' . Str::uuid() . '/' . self::SCREEN;
        $signedPdf = $signedDirectory . '/' . $pdfName;
        $signature = $signedDirectory . '/signature.png';
        $certificate = $signedDirectory . '/certificate.json';
        $stagedCertificate = $signedDirectory . '/certificate.pdf';
        $disk = Storage::disk('local');
        foreach ([
            $reviewed => $sample,
            $signedPdf => $sample,
            $signature => $ink,
            $certificate => '{}',
            $stagedCertificate => $sample,
        ] as $file => $bytes) {
            $disk->put($file, $bytes);
            self::assertTrue(touch($disk->path($file), now()->getTimestamp() - 86_400));
        }
        DB::table('agreement_documents')
            ->where('id', $old->id)
            ->update([
                'status' => 'signed',
                'reviewed_pdf_path' => $reviewed,
                'signed_pdf_path' => $signedPdf,
            ]);
        DB::table('registrations')
            ->where('id', $registration->id)
            ->update([
                'state' => 'signed',
                'current_document_version' => 1,
            ]);
        DB::table('signatures')->insert([
            'document_id' => $old->id,
            'document_sha256' => $old->reviewed_sha256,
            'image_path' => $signature,
            'image_sha256' => hash('sha256', $ink),
            'intent' => '{}',
            'signed_at' => '2026-12-02 00:00:00',
            'workstation_id' => $active->workstation_id,
            'session_id' => $active->id,
            'session_generation' => $active->generation,
            'ua_hash' => hash('sha256', ''),
        ]);

        $path = self::ROOT . '/console/registrations/' . self::REGISTRATION;
        $this
            ->actingAs($owner)
            ->postJson($path . '/transition', [
                'expected_revision' => 1,
                'expected_registration_revision' => 1,
                'reason' => null,
                'action' => 'cancel',
                'cancel_reason' => 'Fictional cancellation.',
            ])
            ->assertOk()
            ->assertJsonPath('kiosk.screen.type', 'welcome');
        $this
            ->getJson($path . '/documents')
            ->assertOk()
            ->assertJsonPath('1.status', 'signed')
            ->assertJsonPath('1.slots', ['reviewed_pdf', 'signed_pdf', 'certificate', 'signature']);

        $this
            ->artisan('tds:purge-agreement-artifacts')
            ->expectsOutput(__('guided.artifact_purge.removed', ['count' => 1]))
            ->assertSuccessful();
        $disk->assertMissing($stagedCertificate);
        $disk->assertExists([$reviewed, $signedPdf, $certificate, $signature]);

        $files = self::ROOT . '/console/documents/' . self::SCREEN . '/files/';
        $signed = $this->get($files . 'signed_pdf', ['Range' => 'bytes=0-3'])->assertStatus(206)->assertHeader(
            'Content-Disposition',
            'attachment; filename="agreement-' . self::SCREEN . '-signed_pdf.pdf"',
        );
        self::assertSame('%PDF', $signed->streamedContent());
        $etag = $signed->headers->get('ETag');
        self::assertNotNull($etag);
        $this->get($files . 'signed_pdf', ['If-None-Match' => $etag])->assertStatus(304);
        self::assertSame(
            $ink,
            $this
                ->get($files . 'signature')
                ->assertOk()
                ->streamedContent(),
        );
        $this->get($files . 'invalid', ['Range' => 'bytes=90000-'])->assertNotFound();

        $this
            ->actingAs(User::factory()->create())
            ->getJson($path . '/documents')
            ->assertNotFound();
        $this->get($files . 'signed_pdf', ['If-None-Match' => $etag, 'Range' => 'bytes=90000-'])->assertNotFound();
        $this->actingAs(User::factory()->create(['role' => StaffRole::Admin]));
        self::assertSame(
            '{}',
            $this
                ->get($files . 'certificate')
                ->assertOk()
                ->streamedContent(),
        );
        $this->get($files . 'signed_pdf', ['Range' => 'bytes=90000-'])->assertStatus(416);
    }

    /** @return array{User, string} */
    private function open(): array
    {
        $token = str_replace(['+', '/', '='], ['-', '_', ''], base64_encode(random_bytes(32)));
        DB::table('workstations')->insert([
            'public_id' => self::STATION,
            'name' => 'Sample counter',
            'generation_changed_at' => '2026-12-02 00:00:00',
            'paired_at' => '2026-12-02 00:00:00',
            'last_seen_at' => '2026-12-02 00:00:00',
            'device_expires_at' => '2099-01-01 00:00:00',
            'device_token_hash' => hash('sha256', $token),
        ]);
        $staff = User::factory()->create();
        $this->actingAs($staff)->withCredentials()->withCookie(Devices::COOKIE, $token);
        $session = $this
            ->postJson(self::ROOT . '/console/workstations/' . self::STATION . '/sessions', [
                'expected_generation' => 0,
            ])
            ->assertCreated()
            ->json('session.public_id');

        return [$staff, $session];
    }

    /** @return array{document_public_id: string, sha256: string, mime: string, pages: int} */
    private function guidedDocument(string $session): array
    {
        $sessionId = DB::table('service_sessions')->where('public_id', $session)->value('id');
        $registration = DB::table('registrations')->insertGetId([
            'public_id' => self::REGISTRATION,
            'session_id' => $sessionId,
            'state' => 'document_review',
            'revision' => 1,
            'created_at' => '2026-12-02 00:00:00',
        ]);
        DB::table('registration_submissions')->insert([
            'registration_id' => $registration,
            'version' => 1,
            'data' => '{}',
            'submitted_at' => '2026-12-02 00:00:00',
            'review_status' => 'confirmed',
        ]);
        $data = '%PDF fictional reviewed agreement';
        $sha = hash('sha256', $data);
        Storage::fake('local');
        Storage::disk('local')->put('sample/reviewed.pdf', $data);
        $common = [
            'registration_id' => $registration,
            'submission_version' => 1,
            'reviewed_pages' => 1,
            'reviewed_sha256' => $sha,
            'prepared_at' => '2026-12-02 00:00:00',
        ];
        DB::table('agreement_documents')->insert([
            ...$common,
            'public_id' => self::SCREEN,
            'version' => 1,
            'status' => 'signed_superseded',
            'reviewed_pdf_path' => 'sample/old.pdf',
            'signed_pdf_path' => 'sample/signed.pdf',
            'signed_sha256' => $sha,
            'certificate' => '{}',
        ]);
        DB::table('agreement_documents')->insert([
            ...$common,
            'public_id' => self::DOC,
            'version' => 2,
            'status' => 'prepared',
            'reviewed_pdf_path' => 'sample/reviewed.pdf',
        ]);
        DB::table('registrations')->update(['current_submission_version' => 1, 'current_document_version' => 2]);
        $ref = ['document_public_id' => self::DOC, 'sha256' => $sha, 'mime' => 'application/pdf', 'pages' => 1];
        DB::table('service_sessions')
            ->where('id', $sessionId)
            ->update(['screen' => json_encode([
                'screen_id' => self::SCREEN,
                'type' => 'document',
                'origin' => 'guided',
                'presented_at' => '2026-12-02 00:00:00',
                'payload' => ['document' => $ref, 'documents' => [self::DOC]],
            ], JSON_THROW_ON_ERROR)]);

        return $ref;
    }
}
