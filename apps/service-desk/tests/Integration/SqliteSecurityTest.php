<?php

namespace Tests\Integration;

use App\Support\AuditLogger;
use App\Support\CanonicalJson;
use App\Support\Idempotency;
use App\Support\Tx;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\HttpException;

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

    public function test_idempotency_reserves_before_rendering_and_reauthorizes_completed_replays(): void
    {
        $scope = [
            'principal_type' => 'staff',
            'principal_id' => '1',
            'action' => 'prepare',
            'resource_public_id' => (string) Str::ulid(),
        ];
        $authorize = static fn(bool $replay) => null;
        $body = ['state' => 'draft', 'version' => 1];
        $reservation = Idempotency::reserve($scope, 'fictional_test_key', $body, $authorize);
        self::assertNull($reservation->response);
        $this->assertDatabaseCount('idempotency_keys', 1);

        $this->assertHttpStatus(409, static fn() => Idempotency::reserve(
            $scope,
            'fictional_test_key',
            $body,
            $authorize,
        ));
        $this->assertHttpStatus(422, static fn() => Idempotency::reserve($scope, 'fictional_test_key', [], $authorize));

        try {
            Tx::write(static function () use ($reservation): never {
                Idempotency::complete($reservation, ['revision' => 2]);
                throw new RuntimeException('rollback smoke');
            });
        } catch (RuntimeException $error) {
            self::assertSame('rollback smoke', $error->getMessage());
        }
        $this->assertHttpStatus(409, static fn() => Idempotency::reserve(
            $scope,
            'fictional_test_key',
            $body,
            $authorize,
        ));

        Tx::write(static fn() => Idempotency::complete($reservation, ['revision' => 2]));
        $replay = Idempotency::reserve(
            $scope,
            'fictional_test_key',
            array_reverse($body, true),
            static function (bool $replay): void {
                self::assertTrue($replay);
            },
        );
        self::assertSame(['revision' => 2], $replay->response);
        $this->assertHttpStatus(403, static fn() => Idempotency::reserve(
            $scope,
            'fictional_test_key',
            $body,
            static fn(bool $replay) => abort(403),
        ));
        $other = Idempotency::reserve([...$scope, 'principal_id' => '2'], 'fictional_test_key', $body, $authorize);
        self::assertNull($other->response);
        Idempotency::release($other);
        $this->assertDatabaseCount('idempotency_keys', 1);

        $this->travel(24)->hours();
        $expired = Idempotency::reserve($scope, 'fictional_test_key', $body, $authorize);
        self::assertNull($expired->response);
        self::assertNotSame($reservation->id, $expired->id);
        $this->assertHttpStatus(409, static fn() => Tx::write(static fn() => Idempotency::complete($reservation, [
            'revision' => 3,
        ])));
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

    public function test_idempotency_key_accepts_only_contract_lengths_and_characters(): void
    {
        $scope = [
            'principal_type' => 'staff',
            'principal_id' => '1',
            'action' => 'prepare',
            'resource_public_id' => (string) Str::ulid(),
        ];
        $authorize = static fn(bool $replay) => null;

        foreach ([str_repeat('a', 15), str_repeat('a', 65), str_repeat('a', 15) . '.'] as $invalid) {
            $this->assertHttpStatus(422, static fn() => Idempotency::reserve($scope, $invalid, [], $authorize));
        }
        foreach ([str_repeat('a', 12) . 'AZ_-', str_repeat('a', 64)] as $valid) {
            self::assertNull(Idempotency::reserve($scope, $valid, [], $authorize)->response);
        }
        $this->assertDatabaseCount('idempotency_keys', 2);
    }

    public function test_canonical_json_preserves_object_and_list_types(): void
    {
        self::assertSame('{"a":[3,2,1],"b":{"0":1,"2":2},"c":"支票","d":{}}', CanonicalJson::encode([
            'd' => (object) [],
            'c' => '支票',
            'b' => [2 => 2, 0 => 1],
            'a' => [3, 2, 1],
        ]));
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

    private function assertHttpStatus(int $status, callable $operation): void
    {
        try {
            $operation();
            self::fail('Expected an HTTP failure.');
        } catch (HttpException $error) {
            self::assertSame($status, $error->getStatusCode());
        }
    }
}
