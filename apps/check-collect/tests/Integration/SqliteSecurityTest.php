<?php

namespace Tests\Integration;

use App\Support\AuditLogger;
use App\Support\CanonicalJson;
use App\Support\Idempotency;
use App\Support\Tx;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PDO;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class SqliteSecurityTest extends TestCase
{
    private string $database;

    protected function setUp(): void
    {
        parent::setUp();
        $this->database = tempnam(sys_get_temp_dir(), 'tds-sqlite-');
        config(['database.connections.sqlite.database' => $this->database]);
        DB::purge('sqlite');
        $this->artisan('migrate:fresh', ['--force' => true])->assertSuccessful();
    }

    protected function tearDown(): void
    {
        DB::purge('sqlite');
        unlink($this->database);
        parent::tearDown();
    }

    public function test_connections_apply_sqlite_pragmas_and_retry_contention_before_mutating(): void
    {
        $connection = DB::connection();
        self::assertEquals(1, $connection->scalar('PRAGMA foreign_keys'));
        self::assertSame('wal', $connection->scalar('PRAGMA journal_mode'));
        self::assertEquals(5000, $connection->scalar('PRAGMA busy_timeout'));

        $other = new PDO('sqlite:' . $this->database);
        $other->exec('BEGIN IMMEDIATE');
        $connection->statement('PRAGMA busy_timeout=1');

        $attempts = 0;
        $connection->beforeStartingTransaction(static function () use (&$attempts, &$other): void {
            $attempts++;
            if ($attempts === 3) {
                $other->exec('ROLLBACK');
            }
        });

        $writes = 0;
        try {
            Tx::write(static function () use (&$writes): void {
                $writes++;
                DB::table('cache')->insert(['key' => 'smoke', 'value' => 'fictional', 'expiration' => 0]);
            });
        } finally {
            // Release the native handle also held by the callback before unlink on Windows.
            $other = null;
        }

        self::assertSame(3, $attempts);
        self::assertSame(1, $writes);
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
        $reservation = Idempotency::reserve($scope, 'test-key', $body, $authorize);
        self::assertNull($reservation->response);
        $this->assertDatabaseCount('idempotency_keys', 1);

        $this->assertHttpStatus(409, static fn() => Idempotency::reserve($scope, 'test-key', $body, $authorize));
        $this->assertHttpStatus(422, static fn() => Idempotency::reserve($scope, 'test-key', [], $authorize));

        try {
            Tx::write(static function () use ($reservation): never {
                Idempotency::complete($reservation, ['revision' => 2]);
                throw new RuntimeException('rollback smoke');
            });
        } catch (RuntimeException $error) {
            self::assertSame('rollback smoke', $error->getMessage());
        }
        $this->assertHttpStatus(409, static fn() => Idempotency::reserve($scope, 'test-key', $body, $authorize));

        Tx::write(static fn() => Idempotency::complete($reservation, ['revision' => 2]));
        $replay = Idempotency::reserve(
            $scope,
            'test-key',
            array_reverse($body, true),
            static function (bool $replay): void {
                self::assertTrue($replay);
            },
        );
        self::assertSame(['revision' => 2], $replay->response);
        $this->assertHttpStatus(403, static fn() => Idempotency::reserve(
            $scope,
            'test-key',
            $body,
            static fn(bool $replay) => abort(403),
        ));
        $other = Idempotency::reserve([...$scope, 'principal_id' => '2'], 'test-key', $body, $authorize);
        self::assertNull($other->response);
        Idempotency::release($other);
        $this->assertDatabaseCount('idempotency_keys', 1);

        $this->travel(24)->hours();
        $expired = Idempotency::reserve($scope, 'test-key', $body, $authorize);
        self::assertNull($expired->response);
        self::assertNotSame($reservation->id, $expired->id);
        $this->assertHttpStatus(409, static fn() => Tx::write(static fn() => Idempotency::complete($reservation, [
            'revision' => 3,
        ])));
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
