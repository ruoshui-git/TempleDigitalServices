<?php

namespace Tests\Integration;

use App\Support\Idempotency;
use App\Support\IdempotencyAccess;
use App\Support\IdempotencyOutcome;
use App\Support\Tx;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use PDO;
use PDOException;

class IdempotencyLeaseTest extends IdempotencyTestCase
{
    public function test_upgrade_keeps_only_eligible_m1_rows_and_matches_the_frozen_schema(): void
    {
        $migrations = database_path('migrations');
        $m1 = $migrations . '/2026_12_01_000002_create_security_tables.php';
        $upgrade = $migrations . '/2026_12_02_000001_upgrade_idempotency_leases.php';
        Schema::drop('idempotency_keys');
        Schema::drop('audit_events');
        DB::table('migrations')
            ->whereIn('migration', [basename($m1, '.php'), basename($upgrade, '.php')])
            ->delete();
        $this->artisan('migrate', [
            '--path' => [$m1],
            '--realpath' => true,
            '--force' => true,
        ])->assertSuccessful();

        $scope = $this->scope();
        $now = time();
        $legacy = [
            ...$scope,
            'request_fingerprint' => hash('sha256', '{}'),
            'response' => '{"revision":2}',
            'created_at' => $now - 10,
            'expires_at' => $now + 100,
        ];
        DB::table('idempotency_keys')->insert([
            [...$legacy, 'id' => 1, 'key' => self::KEY],
            [...$legacy, 'id' => 2, 'key' => 'fictional_pending', 'response' => null],
            [...$legacy, 'id' => 3, 'key' => 'fictional_expired', 'expires_at' => $now - 1],
            [...$legacy, 'id' => 4, 'key' => 'fictional_oversized', 'response' => '"' . str_repeat('a', 65_536) . '"'],
        ]);
        $m1Schema = DB::scalar("SELECT sql FROM sqlite_master WHERE type = 'table' AND name = 'idempotency_keys'");
        $m1Indexes = DB::table('sqlite_master')
            ->where('tbl_name', 'idempotency_keys')
            ->where('type', 'index')
            ->pluck('sql');
        // Fail the final CREATE INDEX after the table has been renamed, copied and dropped.
        DB::statement('DROP INDEX idempotency_keys_expires_at_index');
        DB::statement('CREATE TABLE idempotency_keys_expires_at_index (fixture INTEGER)');
        $before = DB::table('idempotency_keys')->orderBy('id')->get()->toJson();
        $migration = require $upgrade;
        try {
            $migration->up();
            self::fail('Expected the final index creation to fail.');
        } catch (QueryException $error) {
            self::assertStringContainsString(
                'already a table named idempotency_keys_expires_at_index',
                $error->getMessage(),
            );
        }
        self::assertSame($m1Schema, DB::scalar("SELECT sql FROM sqlite_master WHERE name = 'idempotency_keys'"));
        self::assertSame($before, DB::table('idempotency_keys')->orderBy('id')->get()->toJson());
        self::assertNull(DB::scalar("SELECT name FROM sqlite_master WHERE name = 'idempotency_keys_m1'"));
        DB::statement('DROP TABLE idempotency_keys_expires_at_index');
        DB::statement('CREATE INDEX idempotency_keys_expires_at_index ON idempotency_keys (expires_at)');

        $this->artisan('migrate', [
            '--path' => [$upgrade],
            '--realpath' => true,
            '--force' => true,
        ])->assertSuccessful();

        $normative = new PDO('sqlite::memory:');
        $normative->exec($m1Schema);
        foreach ($m1Indexes as $sql) {
            $normative->exec($sql);
        }
        $normative->exec(file_get_contents(base_path('../../docs/project/contracts/idempotency-v1.sql')));
        $schema = "SELECT type, name, sql FROM sqlite_master WHERE tbl_name = 'idempotency_keys' ORDER BY name";
        self::assertSame(
            $normative->query($schema)->fetchAll(PDO::FETCH_ASSOC),
            array_map(static fn(object $row): array => (array) $row, DB::select($schema)),
        );
        $this->assertDatabaseCount('idempotency_keys', 1);
        $this->assertDatabaseHas('idempotency_keys', [
            'id' => 1,
            'key' => self::KEY,
            'scope_version' => 0,
            'response' => $legacy['response'],
            'owner_token' => null,
            'locked_until' => null,
        ]);
        $this->expectDomainError('E-IDEMP-MISMATCH', fn() => $this->reserve($scope, body: (object) []));
    }

    public function test_two_connections_serialize_reservation_and_fence_an_old_owner_after_takeover(): void
    {
        $this->freezeTime();
        $scope = $this->scope();
        DB::connection('contender')->statement('PRAGMA busy_timeout=0');
        self::assertNotSame(DB::connection()->getPdo(), DB::connection('contender')->getPdo());

        $first = $this->reserve($scope, authorize: function () use ($scope): void {
            try {
                $this->onContender(fn() => $this->reserve($scope));
                self::fail('A second writer obtained a reservation while the first held the lock.');
            } catch (PDOException $error) {
                self::assertSame(5, ($error->errorInfo[1] ?? 0) & 255);
            }
        });
        self::assertMatchesRegularExpression('/\A[a-f0-9]{64}\z/', $first->ownerToken);
        self::assertNull($first->outcome);
        $this->assertDatabaseCount('idempotency_keys', 1);
        $this->assertDatabaseHas('idempotency_keys', [
            'locked_until' => now()->getTimestamp() + 120,
            'expires_at' => now()->getTimestamp() + 86_400,
        ]);

        $this->travel(119)->seconds();
        $this->expectDomainError('E-IDEMP-PENDING', fn() => $this->onContender(fn() => $this->reserve($scope)));
        $this->travel(1)->seconds();
        $this->expectDomainError('E-IDEMP-MISMATCH', fn() => $this->onContender(fn() => $this->reserve($scope, body: [
            'expected_revision' => 2,
        ])));
        $winner = $this->onContender(fn() => $this->reserve($scope));
        self::assertSame($first->id, $winner->id);
        self::assertNotSame($first->ownerToken, $winner->ownerToken);

        Idempotency::release($first);
        $this->expectDomainError('E-IDEMP-PENDING', static fn() => Idempotency::mutate($first, static function (): never {
            self::fail('An old owner entered the domain write.');
        }));
        $this->assertDatabaseHas('idempotency_keys', ['id' => $winner->id, 'owner_token' => $winner->ownerToken]);

        $this->travel(5)->seconds();
        $outcome = IdempotencyOutcome::success(201, 'report', (object) ['revision' => 2]);
        $this->onContender(static fn() => Idempotency::mutate($winner, static fn() => $outcome));
        Idempotency::release($winner);
        $this->assertDatabaseHas('idempotency_keys', [
            'id' => $winner->id,
            'owner_token' => null,
            'locked_until' => null,
            'expires_at' => now()->getTimestamp() + 86_400,
        ]);
        $replay = $this->reserve($scope, body: array_reverse(self::BODY, true));
        self::assertNull($replay->ownerToken);
        self::assertEquals($outcome, $replay->outcome);
        $this->expectDomainError('E-IDEMP-MISMATCH', fn() => $this->reserve($scope, body: []));
        $this->travel(24)->hours();
        $fresh = $this->reserve($scope, body: []);
        self::assertSame($winner->id, $fresh->id);
        self::assertNotSame($winner->ownerToken, $fresh->ownerToken);
        Idempotency::release($winner);
        $this->expectDomainError('E-IDEMP-PENDING', fn() => $this->reserve($scope, body: []));
    }

    public function test_expiry_at_completion_rolls_back_domain_and_audit_changes(): void
    {
        $this->freezeTime();
        $scope = $this->scope();
        $attempt = $this->reserve($scope);
        $this->travel(119)->seconds();
        $this->expectDomainError('E-IDEMP-PENDING', fn() => Idempotency::mutate($attempt, function (): IdempotencyOutcome {
            $this->recordMutation();
            $this->travel(1)->seconds();

            return IdempotencyOutcome::success(200, 'report', (object) ['revision' => 2]);
        }));
        $this->onContender(function () use ($scope): void {
            $this->assertDatabaseCount('cache', 0, 'contender');
            $this->assertDatabaseCount('audit_events', 0, 'contender');
            $this->assertDatabaseCount('idempotency_keys', 0, 'contender');
            self::assertNotNull($this->reserve($scope)->ownerToken);
        });
    }

    public function test_lost_fence_rolls_back_its_savepoint_when_an_outer_write_handles_the_error(): void
    {
        $this->freezeTime();
        $attempt = $this->reserve($this->scope());
        Tx::write(fn() => $this->expectDomainError('E-IDEMP-PENDING', fn() => Idempotency::inMutation($attempt, function (): IdempotencyOutcome {
            $this->recordMutation();
            $this->travel(120)->seconds();

            return IdempotencyOutcome::success(201, 'report', (object) ['revision' => 2]);
        })));

        $this->assertDatabaseCount('cache', 0);
        $this->assertDatabaseCount('audit_events', 0);
        $this->assertDatabaseHas('idempotency_keys', ['id' => $attempt->id, 'response' => null]);
        Idempotency::release($attempt);
    }

    public function test_scope_recheck_blocks_domain_writes_and_replay_checks_current_kiosk_generation_and_screen(): void
    {
        $scope = [...$this->scope(), 'principal_type' => 'kiosk', 'action' => 'kiosk.response', 'scope_version' => 4];
        $current = $scope;
        $answered = false;
        $authorize = static function (bool $replay, array $issued) use (&$current, &$answered): void {
            abort_unless($current['principal_id'] === $issued['principal_id'], 404);
            abort_unless($current['scope_version'] === $issued['scope_version'], 409);
            abort_unless($current['resource_public_id'] === $issued['resource_public_id'], 409);
            abort_if(!$replay && $answered, 409);
        };

        $attempt = $this->reserve($scope, authorize: $authorize);
        $nextScreen = (string) Str::ulid();
        $current['resource_public_id'] = $nextScreen;
        $this->expectHttpStatus(409, static fn() => Idempotency::mutate($attempt, static function (): never {
            self::fail('An out-of-scope reservation entered the domain write.');
        }));
        $this->assertDatabaseCount('idempotency_keys', 0);

        $current = $scope;
        $attempt = $this->reserve($scope, authorize: $authorize);
        $outcome = IdempotencyOutcome::success(200, 'screen_response', (object) ['sequence' => 7]);
        Idempotency::mutate($attempt, static fn() => $outcome);
        $answered = true;
        self::assertEquals($outcome, $this->reserve($scope, authorize: $authorize)->outcome);

        $otherPrincipal = [...$scope, 'principal_id' => (string) Str::ulid()];
        $current = $otherPrincipal;
        $this->expectHttpStatus(404, fn() => $this->reserve($scope, authorize: $authorize));
        $answered = false;
        self::assertNull($this->reserve($otherPrincipal, authorize: $authorize)->outcome);

        $otherTarget = [...$scope, 'resource_public_id' => $nextScreen];
        $current = $otherTarget;
        $this->expectHttpStatus(409, fn() => $this->reserve($scope, authorize: $authorize));
        self::assertNull($this->reserve($otherTarget, authorize: $authorize)->outcome);

        $nextGeneration = [...$scope, 'scope_version' => 5];
        $current = $nextGeneration;
        $this->expectHttpStatus(409, fn() => $this->reserve($scope, authorize: $authorize));
        self::assertNull($this->reserve($nextGeneration, authorize: $authorize)->outcome);
        $this->assertDatabaseCount('idempotency_keys', 4);
    }

    public function test_replay_only_grants_can_replay_only_an_exact_completed_success(): void
    {
        $scope = [...$this->scope(), 'principal_type' => 'member', 'action' => 'member.submit', 'scope_version' => 1];
        $replayOnly = static fn() => IdempotencyAccess::ReplayOnly;
        $attempt = $this->reserve($scope);
        $this->expectDomainError('E-SCOPE', fn() => $this->reserve($scope, authorize: $replayOnly));
        $receipt = IdempotencyOutcome::success(200, 'receipt', (object) ['reference' => $scope['resource_public_id']]);
        Idempotency::mutate($attempt, static fn() => $receipt);
        self::assertEquals($receipt, $this->reserve($scope, authorize: $replayOnly)->outcome);
        $this->expectDomainError('E-SCOPE', fn() => $this->reserve($scope, body: [], authorize: $replayOnly));
        $this->expectDomainError('E-SCOPE', fn() => $this->reserve(
            $scope,
            key: 'other_fictional_key',
            authorize: $replayOnly,
        ));
        $version = [...$scope, 'scope_version' => 2];
        $this->expectDomainError('E-SCOPE', fn() => $this->reserve($version, authorize: $replayOnly));
        Idempotency::mutate($this->reserve($version), static fn() => IdempotencyOutcome::error('E-SIGNATURE'));
        $this->expectDomainError('E-SCOPE', fn() => $this->reserve($version, authorize: $replayOnly));
        $this->assertDatabaseCount('idempotency_keys', 2);
    }

    public function test_handover_replay_authorizes_the_selected_report_before_comparing_the_fingerprint(): void
    {
        $scope = [...$this->scope(), 'action' => 'batch.handover'];
        $selected = ['selected_revision' => 2];
        $outcome = IdempotencyOutcome::success(200, 'handover', (object) $selected);
        Idempotency::mutate($this->reserve($scope, body: $selected), static fn() => $outcome);

        $this->expectHttpStatus(403, fn() => $this->reserve(
            $scope,
            body: ['selected_revision' => 3],
            authorize: static fn() => abort(403),
        ));
        $this->expectDomainError('E-IDEMP-MISMATCH', fn() => $this->reserve($scope, body: ['selected_revision' => 3]));
        self::assertEquals($outcome, $this->reserve($scope, body: $selected)->outcome);
    }

    public function test_wire_pending_and_r6_key_validation_use_the_contract_envelopes(): void
    {
        $scope = $this->scope();
        Route::post('/idempotency-test', fn() => response()->json(
            $this->reserve($scope, key: request()->header('Idempotency-Key'))->outcome,
            201,
        ));
        foreach ([null, str_repeat('a', 15), str_repeat('a', 65), str_repeat('a', 15) . '.'] as $key) {
            $headers = $key === null ? [] : ['Idempotency-Key' => $key];
            $this
                ->postJson('/idempotency-test', headers: $headers)
                ->assertUnprocessable()
                ->assertJsonStructure(['message', 'errors' => ['Idempotency-Key']]);
        }
        $this->assertDatabaseCount('idempotency_keys', 0);

        foreach ([str_repeat('a', 12) . 'AZ_-', str_repeat('a', 64)] as $key) {
            $headers = ['Idempotency-Key' => $key];
            $this->postJson('/idempotency-test', headers: $headers)->assertCreated();
            $this
                ->postJson('/idempotency-test', headers: $headers)
                ->assertConflict()
                ->assertHeader('Retry-After', '1')
                ->assertJsonPath('error.code', 'E-IDEMP-PENDING')
                ->assertJsonStructure(['error' => ['code', 'message']]);
        }
        $this->assertDatabaseCount('idempotency_keys', 2);
    }
}
