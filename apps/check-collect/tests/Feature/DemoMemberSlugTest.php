<?php

namespace Tests\Feature;

use App\Models\Location;
use Database\Seeders\DemoSeeder;
use Illuminate\Support\Facades\DB;
use Tests\Integration\FileBackedSqliteTestCase;

final class DemoMemberSlugTest extends FileBackedSqliteTestCase
{
    public function test_launcher_prefers_the_active_demo_location_and_can_fall_back(): void
    {
        $this->withoutVite();
        $other = Location::factory()->create(['slug' => 'aaaaaaaaaa']);
        $first = Location::factory()->create(['slug' => DemoSeeder::MEMBER_SLUG]);
        $this->artisan('tds:demo-member-slug')->expectsOutput(DemoSeeder::MEMBER_SLUG)->assertSuccessful();
        $this->get('/s/' . DemoSeeder::MEMBER_SLUG)->assertOk();

        DB::table('locations')->where('id', $first->id)->update(['active' => false]);
        Location::factory()->create(['slug' => 'zzzzzzzzzz']);
        Location::factory()->create(['slug' => '2222222222', 'active' => false]);
        $this->artisan('tds:demo-member-slug')->expectsOutput($other->slug)->assertSuccessful();
    }

    public function test_launcher_reports_missing_active_location_and_can_succeed_silently(): void
    {
        Location::factory()->create(['active' => false]);
        $this->artisan('tds:demo-member-slug')->assertFailed();
        $this->artisan('tds:demo-member-slug', ['--allow-missing' => true])->doesntExpectOutput()->assertSuccessful();
    }
}
