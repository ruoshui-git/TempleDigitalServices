<?php

namespace Tests\Integration;

use App\Support\Tx;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use PDO;

final class ServiceDeskSchemaTest extends FileBackedSqliteTestCase
{
    private const string TS = '2026-01-01 00:00:00';

    public function test_fresh_laravel_schema_matches_frozen_file_backed_schema(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'tds-frozen-sd-');
        self::assertIsString($file);

        try {
            $frozen = new PDO('sqlite:' . $file);
            $frozen->exec(
                'PRAGMA journal_mode=WAL; PRAGMA busy_timeout=5000; PRAGMA foreign_keys=ON; PRAGMA recursive_triggers=ON;',
            );
            $frozen->exec('CREATE TABLE users (id INTEGER PRIMARY KEY);');
            $sql = file_get_contents(base_path('../../docs/project/contracts/service-desk.sql'));
            self::assertIsString($sql);
            $frozen->exec($sql);

            $reference = $frozen->query(
                'SELECT name FROM sqlite_master WHERE type = \'table\' AND name <> \'users\' ORDER BY name',
            );
            self::assertNotFalse($reference);
            $tables = $reference->fetchAll(PDO::FETCH_COLUMN);
            unset($reference);
            self::assertCount(10, $tables);
            // M1 and lease tables have their own schema tests. CONTRACT ADDITION REQUEST: pairing_attempts table DDL.
            $actualTables = DB::table('sqlite_master')
                ->where('type', 'table')
                ->whereNotIn('name', [
                    'sqlite_sequence',
                    'migrations',
                    'users',
                    'password_reset_tokens',
                    'sessions',
                    'cache',
                    'cache_locks',
                    'audit_events',
                    'idempotency_keys',
                    'pairing_attempts',
                ])
                ->orderBy('name')
                ->pluck('name')
                ->all();
            self::assertSame($tables, $actualTables);
            self::assertSame(self::schema($frozen, $tables), self::schema(DB::getPdo(), $tables));
            self::assertSame([], DB::select('PRAGMA foreign_key_check'));
        } finally {
            unset($frozen);
            unlink($file);
        }
    }

    public function test_frozen_service_desk_probes_against_migrated_database(): void
    {
        DB::table('users')->insert([
            'id' => 1,
            'name' => 'Sample',
            'email' => 'sample@example.test',
            'password' => 'fictional-test-hash',
            'public_id' => self::uid(1),
        ]);
        self::probe("INSERT INTO workstations (id,public_id,name,generation_changed_at) VALUES (1,?,'Sample',?),(2,?,'Sample',?)", [
            self::uid(1),
            self::TS,
            self::uid(2),
            self::TS,
        ]);
        $session = <<<'SQL'
            INSERT INTO service_sessions (id,public_id,workstation_id,generation,employee_id,status,revision,screen,started_at)
            VALUES (?,?,1,?,1,'active',1,'{}',?)
            SQL;
        self::probe($session, [1, self::uid(1), 1, self::TS]);
        self::probe($session, [2, self::uid(2), 2, self::TS], 'UNIQUE constraint failed');
        self::probe(
            'UPDATE workstations SET session_generation=1,active_session_id=1 WHERE id=2',
            [],
            'FOREIGN KEY constraint failed',
        );
        self::probe('UPDATE workstations SET session_generation=1,active_session_id=1 WHERE id=1');
        self::probe('UPDATE workstations SET battery_level=0 WHERE id=1', [], 'CHECK constraint failed');
        foreach (['-1,1', '101,1', '34,2', '34,NULL', 'NULL,1'] as $report) {
            self::probe(
                'UPDATE workstations SET (battery_level,battery_charging,battery_reported_at)=('
                . $report
                . ',?) WHERE id=1',
                [self::TS],
                'CHECK constraint failed',
            );
        }
        self::probe(
            'UPDATE workstations SET battery_level=34,battery_charging=1 WHERE id=1',
            [],
            'CHECK constraint failed',
        );
        self::probe('UPDATE workstations SET battery_level=0,battery_charging=0,battery_reported_at=? WHERE id=1', [
            self::TS,
        ]);
        self::probe('UPDATE workstations SET battery_level=100,battery_charging=1,battery_reported_at=? WHERE id=1', [
            self::TS,
        ]);

        $registration = <<<'SQL'
            INSERT INTO registrations (public_id,session_id,state,revision,created_at)
            VALUES (?,1,'collecting',1,?)
            SQL;
        self::probe($registration, [self::uid(1), self::TS]);
        self::probe($registration, [self::uid(2), self::TS], 'UNIQUE constraint failed');
        $reason = 'UPDATE registrations SET cancel_reason=? WHERE public_id=?';
        self::probe($reason, [str_repeat('样', 500), self::uid(1)]);
        self::probe($reason, [str_repeat('样', 501), self::uid(1)], 'CHECK constraint failed');

        $external = <<<'SQL'
            INSERT INTO external_apps (key,name_zh,name_en,mode,status,public_id)
            VALUES (?,'演示','Sample','iframe','blocked',?)
            SQL;
        self::probe($external, ['chmeetings-test', self::uid(1)]);
        self::probe($external, ['demo', self::uid(1)], 'UNIQUE constraint failed');
        self::probe($external, ['demo', null], 'NOT NULL constraint failed');
        self::probe($external, ['demo', str_repeat('I', 26)], 'CHECK constraint failed');
        self::probe($external, ['demo', self::uid(2)]);
        self::probe(
            "UPDATE external_apps SET url='https://example.invalid/',origin='https://example.invalid'",
            [],
            'CHECK constraint failed',
        );
    }

    /** @param list<string> $tables
     * @return array<string, mixed>
     */
    private static function schema(PDO $db, array $tables): array
    {
        $master = $db->prepare(
            'SELECT type,name,tbl_name,sql FROM sqlite_master WHERE tbl_name IN ('
            . implode(',', array_fill(0, count($tables), '?'))
            . ') ORDER BY type,name',
        );
        $master->execute($tables);
        $schema = [];
        foreach ($master->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $sql = $row['sql'];
            if ($row['name'] === 'workstations' && is_string($sql)) {
                // ALTER TABLE attaches the cross-column check to the new column.
                // Compare the complete check expression whichever form SQLite stores.
                $sql = preg_replace('/^[ \t]*--[^\r\n]*\R/m', '', $sql) ?? $sql;
                $sql = preg_replace('/(battery_reported_at TEXT),\s*CHECK/', '$1 CHECK', $sql) ?? $sql;
            }
            $row['sql'] = $sql === null ? null : preg_replace('/\s+/', ' ', trim($sql));
            $schema['sqlite_master'][] = $row;
        }
        foreach ($tables as $table) {
            foreach (['table_xinfo', 'foreign_key_list', 'index_list'] as $pragma) {
                $statement = $db->prepare('SELECT * FROM pragma_' . $pragma . '(?)');
                $statement->execute([$table]);
                $schema[$table][$pragma] = $statement->fetchAll(PDO::FETCH_ASSOC);
            }
            foreach ($schema[$table]['index_list'] as $index) {
                $statement = $db->prepare('SELECT * FROM pragma_index_xinfo(?)');
                $statement->execute([$index['name']]);
                $schema[$table]['indexes'][$index['name']] = $statement->fetchAll(PDO::FETCH_ASSOC);
            }
        }

        return $schema;
    }

    /** @param list<int|string|null> $bindings */
    private static function probe(string $sql, array $bindings = [], ?string $error = null): void
    {
        try {
            self::assertTrue(Tx::write(static fn(): bool => DB::statement($sql, $bindings)));
            self::assertNull($error, 'Expected SQLite to reject the statement.');
        } catch (QueryException $exception) {
            self::assertNotNull($error);
            self::assertStringContainsString($error, $exception->getMessage());
        }
    }

    private static function uid(int $number): string
    {
        return str_pad((string) $number, 26, '0', STR_PAD_LEFT);
    }
}
