<?php

namespace Tests\Integration;

use Illuminate\Support\Facades\DB;
use Tests\TestCase;

abstract class FileBackedSqliteTestCase extends TestCase
{
    protected string $database = '';

    protected function setUp(): void
    {
        parent::setUp();
        $database = tempnam(sys_get_temp_dir(), 'tds-sqlite-');
        if ($database === false) {
            self::fail('Could not create a temporary SQLite database.');
        }
        $this->database = $database;
        config(['database.connections.sqlite.database' => $this->database]);
        DB::purge('sqlite');
        $this->artisan('migrate:fresh', ['--force' => true])->assertSuccessful();
    }

    protected function tearDown(): void
    {
        try {
            DB::purge('sqlite');
        } finally {
            try {
                parent::tearDown();
            } finally {
                // Windows cannot unlink SQLite files while any PDO handle is open.
                gc_collect_cycles();
                if ($this->database !== '') {
                    unlink($this->database);
                }
            }
        }
    }
}
