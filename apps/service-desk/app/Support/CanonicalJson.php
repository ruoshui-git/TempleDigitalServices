<?php

namespace App\Support;

use InvalidArgumentException;
use stdClass;

final class CanonicalJson
{
    private const int MAX_SAFE_INTEGER = 9_007_199_254_740_991;

    public static function encode(mixed $value): string
    {
        return json_encode(
            self::normalize($value),
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_LINE_TERMINATORS,
        );
    }

    private static function normalize(mixed $value): mixed
    {
        if (is_array($value) || $value instanceof stdClass) {
            if (is_array($value) && array_is_list($value)) {
                return array_map(self::normalize(...), $value);
            }

            return self::normalizeObject((array) $value);
        }

        if (is_int($value) && ($value < -self::MAX_SAFE_INTEGER || $value > self::MAX_SAFE_INTEGER)) {
            throw new InvalidArgumentException('Canonical JSON integer exceeds the safe integer range.');
        }

        return match (get_debug_type($value)) {
            'null', 'string', 'int', 'bool' => $value,
            default => throw new InvalidArgumentException('Canonical JSON requires integers and JSON values.'),
        };
    }

    /** @param array<array-key, mixed> $entries */
    private static function normalizeObject(array $entries): stdClass
    {
        ksort($entries, SORT_STRING);

        return (object) array_map(self::normalize(...), $entries);
    }
}
