<?php

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Integration\FileBackedSqliteTestCase;

uses(FileBackedSqliteTestCase::class);

it('rolls back failed domain migration steps and succeeds on retry', function (): void {
    $path = database_path('migrations/2026_12_02_000002_create_check_collect_domain.php');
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
    DB::statement('CREATE TABLE check_versions (fixture INTEGER)');
    $before = $schema();
    expect($migration->up(...))->toThrow(QueryException::class, 'already exists');
    expect($schema())->toBe($before);

    DB::statement('DROP TABLE check_versions');
    $migration->up();
    expect(Schema::hasTable('batch_reports'))->toBeTrue();

    $before = $schema();
    expect($migration->down(...))->toThrow(LogicException::class, 'pre-upgrade backup');
    expect($schema())->toBe($before);
});
