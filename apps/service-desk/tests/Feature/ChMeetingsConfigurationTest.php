<?php

namespace Tests\Feature;

use App\Enums\StaffRole;
use App\Models\User;
use App\ServiceDesk\ExternalSettings;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Integration\FileBackedSqliteTestCase;

final class ChMeetingsConfigurationTest extends FileBackedSqliteTestCase
{
    private const string SETTINGS = 'https://localhost/console/external-apps';
    private const string URL = 'https://example-temple.chmeetings.com/fixture/deep/link?test=1';

    #[TestWith(['http://example-temple.chmeetings.com/fixture', 409])]
    #[TestWith(['https://example-temple.chmeetings.com:8443/fixture', 409])]
    #[TestWith(['https://example-temple.chmeetings.com.example.test/fixture', 409])]
    #[TestWith(['https://example-temple.chmeetings.com./fixture', 422])]
    #[TestWith(['https://user@example-temple.chmeetings.com/fixture', 422])]
    #[TestWith(['https://example-temple.chmeetings.com/fixture#test', 422])]
    #[TestWith(['https://example-temple.chmeetings.com/space here', 422])]
    #[TestWith([' https://example-temple.chmeetings.com/fixture', 422])]
    #[TestWith(['https://example-temple.chmeetings.com/fixture ', 422])]
    #[TestWith(['https://example-temple.chmeetings.com/a\b', 422])]
    public function test_disallowed_links_cannot_be_activated(string $url, int $status): void
    {
        $this->admin();
        $response = $this->patchJson(self::SETTINGS . '/chmeetings', [
            'url' => $url,
            'status' => 'active',
        ])->assertStatus($status);
        match ($status) {
            422 => $response->assertJsonValidationErrors('url'),
            default => $response->assertJsonPath('error.code', 'E-EXTERNAL-BLOCKED'),
        };
        self::assertDatabaseHas('external_apps', ['key' => 'chmeetings', 'url' => null, 'status' => 'blocked']);
    }

    #[TestWith(['note', 'example-temple.chmeetings.com/forms/fixture'])]
    #[TestWith(['note', 'see https://chmeetings.com/fixture?test=1'])]
    #[TestWith(['names', 'https://example-temple.chmeetings.com./fixture'])]
    #[TestWith(['names', 'deep.example-temple.chmeetings.com/fixture'])]
    #[TestWith(['note', 'https://chmeetings.com'])]
    #[TestWith(['note', 'https://example-temple。chmeetings。com/fixture'])]
    #[TestWith(['names', 'example-temple．chmeetings．com/fixture'])]
    #[TestWith(['note', 'https://example-temple｡chmeetings｡com/fixture'])]
    #[TestWith(['names', 'https://example-temple%2Echmeetings%2ecom/fixture'])]
    #[TestWith(['note', 'example-temple.%63hMEETINGS.c%6fm/fixture'])]
    #[TestWith(['names', 'https://example-temple%E3%80%82chmeetings.com/fixture'])]
    #[TestWith(['note', 'https://échantillon.chmeetings.com/fixture'])]
    #[TestWith(['note', 'https://user@example-temple.chmeetings.com'])]
    #[TestWith(['names', 'https://user:secret@example-temple.chmeetings.com/fixture'])]
    #[TestWith(['note', 'https://example-temple.chmeetings.com@form.example.test/fixture'])]
    public function test_labels_and_notes_reject_chmeetings_references(string $field, string $copy): void
    {
        $this->admin();
        $this
            ->patchJson(self::SETTINGS . '/chmeetings', [
                $field => $field === 'note' ? $copy : ['zh' => $copy, 'en' => 'Fixture'],
            ])
            ->assertConflict()
            ->assertJsonPath('error.code', 'E-EXTERNAL-BLOCKED');
    }

    #[TestWith(['ChMeetings form instructions'])]
    #[TestWith(['See https://form.example.test/fixture'])]
    #[TestWith(['See https://chmeetings%2Ecom.example.test/fixture'])]
    #[TestWith(['Read about ChMeetings at chmeetings.com.'])]
    #[TestWith(['See https://user@form.example.test/fixture'])]
    public function test_labels_and_notes_allow_other_copy(string $copy): void
    {
        $this->admin();
        $this->patchJson(self::SETTINGS . '/chmeetings', [
            'names' => ['zh' => '示例', 'en' => $copy],
            'note' => $copy,
        ])->assertStatus(303);
        self::assertDatabaseHas('external_apps', ['key' => 'chmeetings', 'name_en' => $copy, 'note' => $copy]);
    }

    public function test_availability_tracks_link_allowlist_and_status_in_order(): void
    {
        $this->admin();
        self::assertSame('no_link', ExternalSettings::list(admin: true)[0]['availability']);
        $this
            ->patchJson(self::SETTINGS . '/chmeetings', ['url' => null])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('url');
        $this
            ->patchJson(self::SETTINGS . '/chmeetings', ['origin' => null])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('origin');
        $this->patchJson(self::SETTINGS . '/chmeetings', ['status' => 'active'])->assertConflict();
        $other = 'https://form.example.test/fixture';
        $this->patchJson(self::SETTINGS . '/chmeetings', ['url' => $other])->assertStatus(303);
        self::assertSame('not_allowed', ExternalSettings::list(admin: true)[0]['availability']);
        $this->patchJson(self::SETTINGS . '/chmeetings', ['status' => 'active'])->assertConflict();

        config(['tds.frame_origins' => 'https://form.example.test']);
        self::assertSame('off', ExternalSettings::list(admin: true)[0]['availability']);
        $this->patchJson(self::SETTINGS . '/chmeetings', ['status' => 'active'])->assertStatus(303);
        self::assertSame('ready', ExternalSettings::list(admin: true)[0]['availability']);
        config(['tds.frame_origins' => '']);
        self::assertSame('not_allowed', ExternalSettings::list(admin: true)[0]['availability']);
        self::assertSame('blocked', ExternalSettings::list(admin: false)[0]['status']);
        self::assertArrayNotHasKey('availability', ExternalSettings::list(admin: false)[0]);

        $this->patchJson(self::SETTINGS . '/chmeetings', [
            'url' => self::URL,
            'note' => 'Read about ChMeetings at chmeetings.com.',
        ])->assertStatus(303);
        self::assertSame('ready', ExternalSettings::list(admin: true)[0]['availability']);
        self::assertTrue(ExternalSettings::list(admin: false)[0]['view_only']);
        $this->patchJson(self::SETTINGS . '/chmeetings', ['url' => '', 'status' => 'blocked'])->assertStatus(303);
        self::assertDatabaseHas('external_apps', ['key' => 'chmeetings', 'url' => null, 'origin' => null]);
    }

    public function test_demo_mock_uses_the_configured_listener_as_its_effective_link(): void
    {
        $this->admin();
        config(['tds.demo' => true, 'tds.mock_form_origin' => null, 'tds.frame_origins' => '']);
        $this->postJson(self::SETTINGS, [
            'key' => 'mock-form',
            'names' => ['zh' => '示例', 'en' => 'Fixture'],
            'url' => '',
            'mode' => 'iframe',
            'status' => 'blocked',
            'note' => null,
        ])->assertStatus(303);
        self::assertSame('no_link', ExternalSettings::list(admin: true)[1]['availability']);
        config(['tds.mock_form_origin' => '']);
        self::assertSame('no_link', ExternalSettings::list(admin: true)[1]['availability']);
        $this->patchJson(self::SETTINGS . '/mock-form', ['status' => 'active'])->assertConflict();

        $origin = 'http://mock.example.test';
        config(['tds.mock_form_origin' => $origin]);
        $this->patchJson(self::SETTINGS . '/mock-form', ['status' => 'active'])->assertStatus(303);
        $mock = ExternalSettings::list(admin: true)[1];
        self::assertSame('ready', $mock['availability']);
        self::assertSame($origin, $mock['origin']);
        self::assertSame($origin . '/mock-form', $mock['url']);
        self::assertFalse($mock['view_only']);
        config(['tds.demo' => false]);
        self::assertSame('no_link', ExternalSettings::list(admin: true)[1]['availability']);
        self::assertSame('blocked', ExternalSettings::list(admin: false)[1]['status']);
    }

    #[TestWith([self::URL, 'active', 'active'])]
    #[TestWith([self::URL, 'blocked', 'blocked'])]
    #[TestWith(['https://example-temple.chmeetings.com:8443/fixture', 'active', 'blocked'])]
    public function test_migration_carries_only_valid_links_and_retires_legacy_row(
        string $url,
        string $oldStatus,
        string $newStatus,
    ): void {
        $table = DB::table('external_apps');
        $table->where('key', 'chmeetings')->delete();
        $table->insert([
            'key' => 'chmeetings-test',
            'public_id' => '01K00DE0000000000000000001',
            'name_zh' => '测试',
            'name_en' => 'Fixture',
            'mode' => 'iframe',
            'status' => $oldStatus,
        ]);
        $migration = require database_path('migrations/2026_12_05_000001_retire_live_chmeetings_entry.php');
        $key = 'TDS_CHMEETINGS_URL';
        $previous = $_SERVER[$key] ?? null;
        $_SERVER[$key] = $url;
        try {
            $migration->up();
        } finally {
            if ($previous === null) {
                unset($_SERVER[$key]);
            } else {
                $_SERVER[$key] = $previous;
            }
        }
        self::assertDatabaseHas('external_apps', ['key' => 'chmeetings-test', 'status' => 'blocked']);
        self::assertDatabaseHas('external_apps', [
            'key' => 'chmeetings',
            'status' => $newStatus,
            'url' => $url === self::URL ? self::URL : null,
            'origin' => $url === self::URL ? 'https://example-temple.chmeetings.com' : null,
        ]);
        self::assertSame(['chmeetings'], array_column(ExternalSettings::list(admin: true), 'key'));
        self::assertDatabaseCount('audit_events', 0);
    }

    private function admin(): void
    {
        $this->actingAs(User::factory()->create(['role' => StaffRole::Admin]));
    }
}
