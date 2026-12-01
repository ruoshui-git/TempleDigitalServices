<?php

namespace Tests\Feature;

use App\Models\Location;
use Database\Seeders\DemoSeeder;
use Illuminate\Support\Facades\DB;
use Tests\Integration\FileBackedSqliteTestCase;

final class DemoMemberSlugTest extends FileBackedSqliteTestCase
{
    public function test_demo_seeder_provisions_one_active_launcher_location_and_purpose(): void
    {
        $this->app->detectEnvironment(static fn(): string => 'local');
        $this->withoutVite();
        config(['tds.demo' => true, 'tds.demo_password' => 'fictional-demo-password']);
        $other = Location::factory()->create(['slug' => 'aaaaaaaaaa']);
        $this->seed(DemoSeeder::class);
        $first = Location::query()->where('slug', DemoSeeder::MEMBER_SLUG)->sole();
        $this->seed(DemoSeeder::class);

        $this->assertDatabaseCount('locations', 2);
        $this->assertDatabaseCount('purpose_categories', 1);
        $this->assertDatabaseHas('locations', ['public_id' => $first->public_id, 'active' => true]);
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
