<?php

namespace App\Support;

use InvalidArgumentException;
use stdClass;

final class CanonicalJson
{
    private const int MAX_SAFE_INTEGER = 9_007_199_254_740_991;
    private const int FLAGS =
        JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_LINE_TERMINATORS;

    public static function encode(mixed $value): string
    {
        return match (true) {
            is_array($value) && array_is_list($value) => '[' . implode(',', array_map(self::encode(...), $value)) . ']',
            is_array($value), $value instanceof stdClass => self::object((array) $value),
            default => self::scalar($value),
        };
    }

    private static function scalar(mixed $value): string
    {
        if (is_int($value) && ($value < -self::MAX_SAFE_INTEGER || $value > self::MAX_SAFE_INTEGER)) {
            throw new InvalidArgumentException('Canonical JSON integer exceeds the safe integer range.');
        }

        return match (get_debug_type($value)) {
            'null', 'string', 'int', 'bool' => json_encode($value, self::FLAGS),
            default => throw new InvalidArgumentException('Canonical JSON requires integers and JSON values.'),
        };
    }

    /** @param array<array-key, mixed> $entries */
    private static function object(array $entries): string
    {
        ksort($entries, SORT_STRING);
        $pairs = [];
        foreach ($entries as $name => $value) {
            $pairs[] = json_encode((string) $name, self::FLAGS) . ':' . self::encode($value);
        }

        return '{' . implode(',', $pairs) . '}';
    }
}
