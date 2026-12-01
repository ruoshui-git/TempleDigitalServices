<?php

namespace Tests\Integration;

use App\Support\AuditLogger;
use App\Support\CanonicalJson;
use App\Support\Tx;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;

class SqliteSecurityTest extends FileBackedSqliteTestCase
{
    public function test_fresh_connections_apply_sqlite_pragmas(): void
    {
        DB::purge('sqlite');
        $connection = DB::connection();
        self::assertEquals(1, $connection->scalar('PRAGMA foreign_keys'));
        self::assertSame('wal', $connection->scalar('PRAGMA journal_mode'));
        self::assertEquals(5000, $connection->scalar('PRAGMA busy_timeout'));
        self::assertEquals(1, $connection->scalar('PRAGMA recursive_triggers'));
    }

    public function test_audit_is_allowlisted_atomic_and_insert_only_even_in_direct_sql(): void
    {
        $event = [
            'actor_type' => 'staff',
            'actor_id' => 1,
            'action' => 'session.start',
            'subject_type' => 'session',
            'subject_public_id' => (string) Str::ulid(),
        ];
        Tx::write(static fn() => AuditLogger::record($event, [
            'status' => 'active',
            'revision' => 1,
            'amount_cents' => 100,
            'signature' => 'fictional',
        ]));

        $row = (array) DB::table('audit_events')->first();
        self::assertSame('{"revision":1,"status":"active"}', $row['changes']);

        foreach ([
            static fn() => DB::table('audit_events')->update(['action' => 'change']),
            static fn() => DB::table('audit_events')->delete(),
            static fn() => DB::statement('INSERT OR REPLACE INTO audit_events SELECT * FROM audit_events WHERE id = ?', [
                $row['id'],
            ]),
        ] as $write) {
            try {
                $write();
                self::fail('SQLite accepted a write against an existing audit event.');
            } catch (QueryException $error) {
                self::assertStringContainsString('append-only', $error->getMessage());
            }
        }

        try {
            Tx::write(static function () use ($event): never {
                AuditLogger::record($event);
                throw new RuntimeException('rollback smoke');
            });
        } catch (RuntimeException $error) {
            self::assertSame('rollback smoke', $error->getMessage());
        }
        $this->assertDatabaseCount('audit_events', 1);

        $this->expectException(QueryException::class);
        DB::table('users')->insert([
            'name' => 'Fictional Staff',
            'email' => 'invalid-role@example.test',
            'password' => 'fixture-hash',
            'role' => 'unrecognized',
        ]);
    }

    public function test_audit_rejects_unknown_codes(): void
    {
        $event = [
            'actor_type' => 'staff',
            'actor_id' => 1,
            'action' => 'session.takeover',
            'subject_type' => 'session',
            'subject_public_id' => (string) Str::ulid(),
        ];

        foreach (['actor_type', 'action', 'subject_type', 'reason'] as $field) {
            try {
                Tx::write(static fn() => AuditLogger::record(
                    $field === 'reason' ? $event : [...$event, $field => 'unknown'],
                    reason: $field === 'reason' ? 'unknown' : null,
                ));
                self::fail('Expected the audit code to be rejected.');
            } catch (InvalidArgumentException $error) {
                self::assertSame('Invalid audit code.', $error->getMessage());
            }
        }

        $this->assertDatabaseCount('audit_events', 0);
        Tx::write(static fn() => AuditLogger::record($event, reason: 'admin_intervention'));
        $this->assertDatabaseHas('audit_events', ['reason' => 'admin_intervention']);
    }

    public function test_canonical_json_preserves_object_and_list_types(): void
    {
        self::assertSame('{"a":[3,2,1],"b":{"0":1,"2":2},"c":"支票","d":{}}', CanonicalJson::encode([
            'd' => (object) [],
            'c' => '支票',
            'b' => [2 => 2, 0 => 1],
            'a' => [3, 2, 1],
        ]));
        self::assertSame('{"\u0000key":2,"z":1}', CanonicalJson::encode((object) ['z' => 1, "\0key" => 2]));
    }

    public function test_canonical_json_accepts_only_safe_integers(): void
    {
        self::assertSame(
            '[-9007199254740991,9007199254740991]',
            CanonicalJson::encode([-9_007_199_254_740_991, 9_007_199_254_740_991]),
        );

        foreach ([-9_007_199_254_740_992, 9_007_199_254_740_992, 1.0] as $invalid) {
            try {
                CanonicalJson::encode(['nested' => [$invalid]]);
                self::fail('Expected the number to be rejected.');
            } catch (InvalidArgumentException $error) {
                self::assertStringStartsWith('Canonical JSON', $error->getMessage());
            }
        }
    }
}
