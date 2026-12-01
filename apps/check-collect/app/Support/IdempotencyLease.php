<?php

namespace App\Support;

use Closure;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use SensitiveParameter;
use stdClass;

/**
 * @internal
 * @phpstan-import-type ScopedIdentity from IdempotencyReservation
 * @phpstan-type Lease array{owner_token: string, locked_until: int}
 */
final class IdempotencyLease
{
    public const int TTL_SECONDS = 86_400;

    private const int LEASE_SECONDS = 120;

    /**
     * @param ScopedIdentity $scope
     * @param Closure(bool, ScopedIdentity): (IdempotencyAccess|null) $authorize
     */
    public static function acquire(
        array $scope,
        #[SensitiveParameter]
        string $key,
        string $fingerprint,
        Closure $authorize,
    ): IdempotencyReservation {
        $now = now()->getTimestamp();
        $identity = [...$scope, 'key' => $key];
        $rows = DB::table('idempotency_keys')->where($identity);
        $record = (clone $rows)->where('expires_at', '>', $now)->first();
        $replayOnly = $authorize($record?->response !== null, $scope) === IdempotencyAccess::ReplayOnly;

        if ($record !== null && !hash_equals((string) $record->request_fingerprint, $fingerprint)) {
            throw $replayOnly ? IdempotencyException::scope() : IdempotencyException::mismatch();
        }

        if ($record?->response !== null) {
            $outcome = IdempotencyOutcomeCodec::decode((string) $record->response);
            if ($replayOnly && !$outcome?->isSuccess()) {
                throw IdempotencyException::scope();
            }

            if ($outcome === null) {
                throw IdempotencyException::mismatch();
            }

            return new IdempotencyReservation((int) $record->id, $scope, null, $authorize, $outcome);
        }

        if ($replayOnly) {
            throw IdempotencyException::scope();
        }

        $ownerToken = bin2hex(random_bytes(32));
        $lease = ['owner_token' => $ownerToken, 'locked_until' => $now + self::LEASE_SECONDS];
        if ($record !== null) {
            self::takeOver($rows, $record, $fingerprint, $now, $lease);

            return new IdempotencyReservation((int) $record->id, $scope, $ownerToken, $authorize);
        }

        $rows->where('expires_at', '<=', $now)->delete();
        $id = DB::table('idempotency_keys')->insertGetId([
            ...$identity,
            ...$lease,
            'request_fingerprint' => $fingerprint,
            'created_at' => $now,
            'expires_at' => $now + self::TTL_SECONDS,
        ]);

        return new IdempotencyReservation($id, $scope, $ownerToken, $authorize);
    }

    /** @param Lease $lease */
    private static function takeOver(
        Builder $rows,
        #[SensitiveParameter]
        stdClass $record,
        string $fingerprint,
        int $now,
        #[SensitiveParameter]
        array $lease,
    ): void {
        $updated = $rows
            ->where('id', $record->id)
            ->where('owner_token', $record->owner_token)
            ->where('request_fingerprint', $fingerprint)
            ->whereNull('response')
            ->where('locked_until', '<=', $now)
            ->where('expires_at', '>', $now)
            ->update($lease);

        if ($updated !== 1) {
            throw IdempotencyException::pending();
        }
    }

    public static function ownedPending(IdempotencyReservation $reservation): Builder
    {
        return DB::table('idempotency_keys')
            ->where($reservation->scope)
            ->where('id', $reservation->id)
            ->where('owner_token', $reservation->ownerToken)
            ->whereNull('response');
    }
}
