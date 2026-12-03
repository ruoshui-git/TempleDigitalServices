<?php

namespace Tests\Feature;

use App\Enums\StaffRole;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Integration\FileBackedSqliteTestCase;

final class ChMeetingsConfigurationTest extends FileBackedSqliteTestCase
{
    private const string ROOT = 'https://localhost';
    private const string TENANT_ORIGIN = 'https://example-temple.chmeetings.com';

    #[TestWith(['http://example-temple.chmeetings.com/forms/fixture', self::TENANT_ORIGIN])]
    #[TestWith(['https://example-temple.chmeetings.com:8443/forms/fixture', self::TENANT_ORIGIN . ':8443'])]
    #[TestWith(['https://user@example-temple.chmeetings.com/forms/fixture', self::TENANT_ORIGIN])]
    #[TestWith(['https://a.b.chmeetings.com/forms/fixture', 'https://a.b.chmeetings.com'])]
    #[TestWith(['https://x.chmeetings.com.example/forms/fixture', 'https://x.chmeetings.com.example'])]
    #[TestWith(['https://example-temple.chmeetings.com/fictional-org/forms/fixture', self::TENANT_ORIGIN])]
    #[TestWith(['https://app.chmeetings.com/forms/fixture', 'https://app.chmeetings.com'])]
    #[TestWith(['https://www.chmeetings.com/forms/fixture', 'https://www.chmeetings.com'])]
    #[TestWith(['https://Example-temple.chmeetings.com/forms/fixture', self::TENANT_ORIGIN])]
    #[TestWith(['https://-temple.chmeetings.com/forms/fixture', 'https://-temple.chmeetings.com'])]
    #[TestWith(['https://example-temple.chmeetings.com/forms/fixture?test=1', self::TENANT_ORIGIN])]
    #[TestWith(['https://example-temple.chmeetings.com/forms/fixture#test', self::TENANT_ORIGIN])]
    #[TestWith(['https://example-temple.chmeetings.com/forms/..', self::TENANT_ORIGIN])]
    #[TestWith(['https://example-temple.chmeetings.com/forms/%2e%2e', self::TENANT_ORIGIN])]
    #[TestWith(['https://example-temple.chmeetings.com/forms/a%2Fb', self::TENANT_ORIGIN])]
    #[TestWith(['https://example-temple.chmeetings.com/forms/a\b', self::TENANT_ORIGIN])]
    #[TestWith(['https://example-temple.chmeetings.com/forms/fixture.json', self::TENANT_ORIGIN])]
    #[TestWith(['https://app.chmeetings.com/../forms/fixture', 'https://app.chmeetings.com'])]
    #[TestWith(['https://app.chmeetings.com/%2e%2e/forms/fixture', 'https://app.chmeetings.com'])]
    #[TestWith(['https://example-temple.chmeetings.com./forms/fixture', self::TENANT_ORIGIN])]
    #[TestWith(['https://example-temple.chmeetings.com:0443/forms/fixture', self::TENANT_ORIGIN])]
    #[TestWith(['https://example-temple.chmeetings.com/forms/fixture ', self::TENANT_ORIGIN])]
    #[TestWith(["https://example-temple.chmeetings.com/forms/fixture\n", self::TENANT_ORIGIN])]
    public function test_invalid_chmeetings_urls_cannot_be_activated(string $url, string $origin): void
    {
        config(['tds.chmeetings_url' => $url, 'tds.frame_origins' => $origin]);
        $this->actingAs(User::factory()->create(['role' => StaffRole::Admin]));
        DB::table('external_apps')->insert([
            'key' => 'chmeetings-test',
            'public_id' => (string) Str::ulid(),
            'name_zh' => '虚构表单',
            'name_en' => 'Fictional form',
            'mode' => 'iframe',
            'status' => 'blocked',
        ]);
        $this
            ->patchJson(self::ROOT . '/console/external-apps/chmeetings-test', ['status' => 'active'])
            ->assertConflict()
            ->assertJsonPath('error.code', 'E-EXTERNAL-BLOCKED');
    }

    #[TestWith(['https://chmeetings.com'])]
    #[TestWith([self::TENANT_ORIGIN])]
    #[TestWith(['https://a.b.chmeetings.com'])]
    public function test_chmeetings_hosts_are_reserved_for_the_live_entry(string $origin): void
    {
        config(['tds.frame_origins' => $origin]);
        $this->actingAs(User::factory()->create(['role' => StaffRole::Admin]));
        $this
            ->postJson(self::ROOT . '/console/external-apps', [
                'key' => 'sample-app',
                'names' => ['zh' => '示例', 'en' => 'Sample'],
                'url' => $origin . '/forms/fixture',
                'origin' => $origin,
                'mode' => 'iframe',
                'status' => 'active',
                'note' => null,
            ])
            ->assertConflict()
            ->assertJsonPath('error.code', 'E-EXTERNAL-BLOCKED');
    }

    #[TestWith(['example-temple.chmeetings.com/forms/fixture'])]
    #[TestWith(['see a.b.chmeetings.com/forms/fixture'])]
    #[TestWith(['APP.CHMEETINGS.COM/fictional-org/forms/fixture'])]
    #[TestWith(['https://example-temple.chmeetings.com./forms/fixture'])]
    public function test_labels_and_notes_cannot_carry_live_form_references(string $note): void
    {
        $this->actingAs(User::factory()->create(['role' => StaffRole::Admin]));
        DB::table('external_apps')->insert([
            'key' => 'chmeetings-test',
            'public_id' => (string) Str::ulid(),
            'name_zh' => '虚构表单',
            'name_en' => 'Fictional form',
            'mode' => 'iframe',
            'status' => 'blocked',
        ]);
        $this
            ->patchJson(self::ROOT . '/console/external-apps/chmeetings-test', ['note' => $note])
            ->assertConflict()
            ->assertJsonPath('error.code', 'E-EXTERNAL-BLOCKED');
    }

    public function test_notes_may_mention_chmeetings_without_a_form_reference(): void
    {
        $this->actingAs(User::factory()->create(['role' => StaffRole::Admin]));
        DB::table('external_apps')->insert([
            'key' => 'chmeetings-test',
            'public_id' => (string) Str::ulid(),
            'name_zh' => '虚构表单',
            'name_en' => 'Fictional form',
            'mode' => 'iframe',
            'status' => 'blocked',
        ]);
        $this->patchJson(self::ROOT . '/console/external-apps/chmeetings-test', [
            'note' => 'View-only ChMeetings form; see chmeetings.com help.',
        ])->assertRedirect();
        $this->assertDatabaseHas('external_apps', [
            'key' => 'chmeetings-test',
            'note' => 'View-only ChMeetings form; see chmeetings.com help.',
        ]);
    }
}
