<?php

namespace App\Support;

use Closure;
use Illuminate\Support\Facades\DB;
use LogicException;

final class Idempotency
{
    private const int TTL_SECONDS = 86_400;

    /**
     * Authorize against current state. The callback receives true for a completed replay.
     * Only a reservation with no response may proceed to rendering and mutation.
     *
     * @param array{principal_type: string, principal_id: string, action: string, resource_public_id: string} $scope
     * @param Closure(bool): void $authorize
     */
    public static function reserve(array $scope, string $key, mixed $body, Closure $authorize): IdempotencyReservation
    {
        if (DB::transactionLevel() !== 0) {
            throw new LogicException('An idempotency reservation requires its own transaction.');
        }

        abort_unless(preg_match('/^[A-Za-z0-9._-]{1,128}$/D', $key) === 1, 422);

        $identity = [
            'principal_type' => $scope['principal_type'],
            'principal_id' => $scope['principal_id'],
            'action' => $scope['action'],
            'resource_public_id' => $scope['resource_public_id'],
            'key' => $key,
        ];
        $fingerprint = hash('sha256', CanonicalJson::encode($body));

        return Tx::write(static function () use ($identity, $fingerprint, $authorize): IdempotencyReservation {
            $now = now()->getTimestamp();
            $record = DB::table('idempotency_keys')->where($identity)->first();
            $active = $record !== null && (int) $record->expires_at > $now;
            $completed = $active && $record->response !== null;

            $authorize($completed);

            if (!$active) {
                DB::table('idempotency_keys')->where($identity)->where('expires_at', '<=', $now)->delete();

                return new IdempotencyReservation(DB::table('idempotency_keys')->insertGetId([
                    ...$identity,
                    'request_fingerprint' => $fingerprint,
                    'created_at' => $now,
                    'expires_at' => $now + self::TTL_SECONDS,
                ]));
            }

            abort_unless(hash_equals((string) $record->request_fingerprint, $fingerprint), 422);
            abort_unless($completed, 409, headers: ['Retry-After' => '1']);

            /** @var array<string, mixed> $response */
            $response = json_decode((string) $record->response, true, flags: JSON_THROW_ON_ERROR);

            return new IdempotencyReservation((int) $record->id, $response);
        });
    }

    /**
     * Call inside the same write transaction as the mutation and audit event.
     *
     * @param array<string, mixed> $response
     */
    public static function complete(IdempotencyReservation $reservation, array $response): void
    {
        if (DB::transactionLevel() === 0 || $reservation->response !== null) {
            throw new LogicException('Completion requires an owned reservation and mutation transaction.');
        }

        $updated = DB::table('idempotency_keys')
            ->where('id', $reservation->id)
            ->whereNull('response')
            ->where('expires_at', '>', now()->getTimestamp())
            ->update(['response' => CanonicalJson::encode((object) $response)]);

        abort_unless($updated === 1, 409);
    }

    /**
     * Release after rollback and artifact cleanup, when the caller owns the reservation.
     */
    public static function release(IdempotencyReservation $reservation): void
    {
        if (DB::transactionLevel() !== 0 || $reservation->response !== null) {
            throw new LogicException('Release requires an owned reservation outside the mutation transaction.');
        }

        Tx::write(
            static fn() => DB::table('idempotency_keys')
                ->where('id', $reservation->id)
                ->whereNull('response')
                ->delete(),
        );
    }
}
