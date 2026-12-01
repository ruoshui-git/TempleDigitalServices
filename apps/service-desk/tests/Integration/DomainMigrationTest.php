<?php

use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Integration\FileBackedSqliteTestCase;

uses(FileBackedSqliteTestCase::class);

it('rolls back failed domain migration steps and succeeds on retry', function (): void {
    $path = database_path('migrations/2026_12_02_000002_create_service_desk_domain.php');
    $foundation = array_values(array_filter(
        glob(database_path('migrations/*.php')),
        static fn(string $file): bool => strcmp($file, $path) < 0,
    ));
    DB::purge('sqlite');
    config(['database.connections.sqlite.database' => ':memory:']);
    foreach ($foundation as $file) {
        (require $file)->up();
    }

    $schema = static fn(): string => DB::table('sqlite_master')->orderBy('name')->get()->toJson();
    $migration = require $path;
    DB::statement('CREATE TABLE service_sessions (fixture INTEGER)');
    $before = $schema();
    expect($migration->up(...))->toThrow(QueryException::class, 'already exists');
    expect($schema())->toBe($before);

    DB::statement('DROP TABLE service_sessions');
    $migration->up();
    expect(Schema::hasTable('signatures'))->toBeTrue();

    $stamp = '2026-01-01 00:00:00';
    DB::table('workstations')->insert([
        'id' => 1,
        'public_id' => '00000000000000000000000001',
        'name' => 'Fictional workstation',
        'session_generation' => 1,
        'generation_changed_at' => $stamp,
    ]);
    DB::table('service_sessions')->insert([
        'id' => 1,
        'public_id' => '00000000000000000000000002',
        'workstation_id' => 1,
        'generation' => 1,
        'employee_id' => User::factory()->create()->id,
        'status' => 'active',
        'revision' => 1,
        'screen' => '{}',
        'started_at' => $stamp,
    ]);
    DB::table('workstations')->where('id', 1)->update(['active_session_id' => 1]);

    DB::statement('ALTER TABLE session_events RENAME TO session_events_fixture');
    $before = $schema();
    expect($migration->down(...))->toThrow(QueryException::class, 'no such table');
    expect($schema())
        ->toBe($before)
        ->and(DB::table('workstations')->where('id', 1)->value('active_session_id'))
        ->toBe(1);

    DB::statement('ALTER TABLE session_events_fixture RENAME TO session_events');
    $migration->down();
    expect(Schema::hasTable('workstations'))->toBeFalse()->and(Schema::hasTable('signatures'))->toBeFalse();
});
