<?php

namespace App\Support;

use Closure;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use LogicException;
use SensitiveParameter;
use Throwable;

/**
 * @phpstan-import-type Scope from IdempotencyReservation
 * @phpstan-import-type ScopedIdentity from IdempotencyReservation
 */
final class Idempotency
{
    /**
     * Pass validated, fingerprint-ready input. The authorizer reloads the current
     * principal and exact target under the lock. For a kiosk it checks generation
     * and screen even for a replay, which skips only pre-transition guards.
     * Return ReplayOnly for a currently valid member receipt or replay-only grant.
     *
     * @param Scope $scope
     * @param Closure(bool, ScopedIdentity): (IdempotencyAccess|null) $authorize
     */
    public static function reserve(
        array $scope,
        #[SensitiveParameter]
        ?string $key,
        #[SensitiveParameter]
        mixed $body,
        Closure $authorize,
    ): IdempotencyReservation {
        if (DB::transactionLevel() !== 0) {
            throw new LogicException('An idempotency reservation requires its own transaction.');
        }

        if ($key === null || preg_match('/\A[A-Za-z0-9_-]{16,64}\z/', $key) !== 1) {
            throw ValidationException::withMessages(['Idempotency-Key' => __('idempotency.invalid_key')]);
        }

        $scope += ['scope_version' => 0];
        $fingerprint = hash('sha256', CanonicalJson::encode($body));

        return Tx::write(static fn() => IdempotencyLease::acquire($scope, $key, $fingerprint, $authorize));
    }

    /**
     * Use for database-only mutations. The callback returns an outcome or throws
     * on a transient or non-cacheable failure.
     *
     * @param Closure(): IdempotencyOutcome $mutation
     */
    public static function mutate(IdempotencyReservation $reservation, Closure $mutation): IdempotencyOutcome
    {
        if (DB::transactionLevel() !== 0 || $reservation->ownerToken === null) {
            throw new LogicException('An idempotent mutation requires an owned reservation and its own transaction.');
        }

        try {
            return Tx::write(static fn() => self::inMutation($reservation, $mutation));
        } catch (Throwable $error) {
            self::release($reservation);
            throw $error;
        }
    }

    /**
     * Use within the publisher's write transaction. Domain writes and successful
     * completion share a savepoint. Release outside the transaction after artifact cleanup.
     *
     * @param Closure(): IdempotencyOutcome $mutation
     */
    public static function inMutation(IdempotencyReservation $reservation, Closure $mutation): IdempotencyOutcome
    {
        if (DB::transactionLevel() === 0 || $reservation->ownerToken === null) {
            throw new LogicException('An idempotent mutation requires an owned reservation and write transaction.');
        }

        if (!self::liveAttempt($reservation, now()->getTimestamp())->exists()) {
            throw IdempotencyException::pending();
        }

        if (($reservation->authorize)(false, $reservation->scope) === IdempotencyAccess::ReplayOnly) {
            throw IdempotencyException::scope();
        }

        try {
            return Tx::write(static function () use ($reservation, $mutation): IdempotencyOutcome {
                $result = $mutation();
                if (!$result->isSuccess()) {
                    throw new IdempotentMutationRejected($result);
                }

                return self::complete($reservation, $result);
            });
        } catch (IdempotentMutationRejected $rejection) {
            // Retain the deterministic outcome after rolling back domain writes.
            return self::complete($reservation, $rejection->outcome);
        }
    }

    private static function complete(
        IdempotencyReservation $reservation,
        IdempotencyOutcome $outcome,
    ): IdempotencyOutcome {
        $encoded = IdempotencyOutcomeCodec::encode($outcome);
        $now = now()->getTimestamp();
        $updated = self::liveAttempt($reservation, $now)
            ->update([
                'response' => $encoded,
                'owner_token' => null,
                'locked_until' => null,
                'expires_at' => $now + IdempotencyLease::TTL_SECONDS,
            ]);
        if ($updated !== 1) {
            throw IdempotencyException::pending();
        }

        return $outcome;
    }

    public static function release(IdempotencyReservation $reservation): void
    {
        if (DB::transactionLevel() !== 0 || $reservation->ownerToken === null) {
            throw new LogicException('Release requires an owned reservation outside the mutation transaction.');
        }

        Tx::write(static fn() => IdempotencyLease::ownedPending($reservation)->delete());
    }

    private static function liveAttempt(IdempotencyReservation $reservation, int $now): Builder
    {
        return IdempotencyLease::ownedPending($reservation)
            ->where('locked_until', '>', $now)
            ->where('expires_at', '>', $now);
    }
}
