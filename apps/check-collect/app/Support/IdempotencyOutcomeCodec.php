<?php

declare(strict_types=1);

namespace App\Support;

use InvalidArgumentException;
use stdClass;
use TypeError;

/** @internal */
final class IdempotencyOutcomeCodec
{
    public const int MAX_BYTES = 65_536;

    public static function encode(IdempotencyOutcome $outcome): string
    {
        $payload = $outcome->isSuccess()
            ? ['result' => ['type' => $outcome->resultType, 'reference' => $outcome->reference]]
            : ['error' => ['code' => $outcome->errorCode, 'fields' => $outcome->fields]];
        $encoded = CanonicalJson::encode(['status' => $outcome->status, ...$payload]);

        if (strlen($encoded) > self::MAX_BYTES) {
            throw new InvalidArgumentException('The idempotency outcome exceeds its storage limit.');
        }

        return $encoded;
    }

    /** Existing M1 rows have no typed envelope and cannot produce a v1 replay. */
    public static function decode(string $encoded): ?IdempotencyOutcome
    {
        $value = (array) json_decode($encoded, flags: JSON_THROW_ON_ERROR);
        ['status' => $status, 'result' => $result, 'error' => $error] = $value
        + [
            'status' => null,
            'result' => null,
            'error' => null,
        ];

        try {
            return $result !== null ? self::decodeResult($status, $result) : self::decodeError($status, $error);
        } catch (InvalidArgumentException|TypeError) {
            // Treat a legacy response that resembles an invalid v1 envelope as opaque.
            return null;
        }
    }

    private static function decodeResult(int $status, stdClass $result): IdempotencyOutcome
    {
        return IdempotencyOutcome::success($status, $result->type ?? null, $result->reference ?? null);
    }

    private static function decodeError(int $status, stdClass $error): ?IdempotencyOutcome
    {
        $outcome = IdempotencyOutcome::error($error->code ?? null, $error->fields ?? null);

        return $outcome->status === $status ? $outcome : null;
    }
}
