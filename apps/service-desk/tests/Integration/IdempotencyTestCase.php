<?php

namespace Tests\Integration;

use App\Support\Idempotency;
use App\Support\IdempotencyAccess;
use App\Support\IdempotencyException;
use App\Support\IdempotencyReservation;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpException;

abstract class IdempotencyTestCase extends FileBackedSqliteTestCase
{
    protected const string KEY = 'fictional_test_key';
    protected const array BODY = ['state' => 'draft', 'expected_revision' => 1];

    protected function setUp(): void
    {
        parent::setUp();
        config(['database.connections.contender' => config('database.connections.sqlite')]);
    }

    protected function tearDown(): void
    {
        try {
            DB::purge('contender');
        } finally {
            parent::tearDown();
        }
    }

    protected function scope(): array
    {
        return [
            'principal_type' => 'staff',
            'principal_id' => (string) Str::ulid(),
            'action' => 'batch.prepare',
            'resource_public_id' => (string) Str::ulid(),
        ];
    }

    protected function reserve(
        array $scope,
        ?string $key = self::KEY,
        mixed $body = self::BODY,
        ?Closure $authorize = null,
    ): IdempotencyReservation {
        return Idempotency::reserve($scope, $key, $body, $authorize ?? static fn() => IdempotencyAccess::Write);
    }

    protected function recordMutation(string $value = 'fictional'): void
    {
        DB::table('cache')->insert(['key' => 'mutation-test', 'value' => $value, 'expiration' => 0]);
        DB::table('audit_events')->insert([
            'actor_type' => 'staff',
            'actor_id' => 'fixture',
            'action' => 'batch.prepare',
            'subject_type' => 'batch',
            'subject_public_id' => (string) Str::ulid(),
            'changes' => '{}',
            'request_id' => (string) Str::ulid(),
            'created_at' => now(),
        ]);
    }

    protected function onContender(Closure $callback): mixed
    {
        DB::setDefaultConnection('contender');

        try {
            return $callback();
        } finally {
            DB::setDefaultConnection('sqlite');
        }
    }

    protected function expectDomainError(string $code, Closure $callback): void
    {
        try {
            $callback();
            self::fail('Expected a domain failure.');
        } catch (IdempotencyException $error) {
            self::assertSame($code, $error->errorCode);
        }
    }

    protected function expectHttpStatus(int $status, Closure $callback): void
    {
        try {
            $callback();
            self::fail('Expected an HTTP failure.');
        } catch (HttpException $error) {
            self::assertSame($status, $error->getStatusCode());
        }
    }
}
