<?php

namespace App\ServiceDesk;

use Illuminate\Validation\ValidationException;
use stdClass;

// These scalar guards have independent validation branches for each DTO field type.
// @mago-expect lint:cyclomatic-complexity
final class DeskInput
{
    public const int MAX_SAFE_INTEGER = 9_007_199_254_740_991;

    /** @param list<string> $keys */
    public static function object(mixed $value, array $keys, string $field = 'body'): stdClass
    {
        if (!$value instanceof stdClass || count((array) $value) !== count($keys)) {
            self::invalid($field);
        }
        foreach ($keys as $key) {
            if (!property_exists($value, $key)) {
                self::invalid($field);
            }
        }

        return $value;
    }

    public static function integer(mixed $value, string $field, int $minimum = 1): int
    {
        if (!is_int($value) || $value < $minimum || $value > self::MAX_SAFE_INTEGER) {
            self::invalid($field);
        }

        return $value;
    }

    public static function text(mixed $value, string $field, int $max, bool $multiline = false): string
    {
        if (!is_string($value)) {
            self::invalid($field);
        }
        $value = trim($value, " \t\n\r");
        if (
            $value === ''
            || mb_strlen($value) > $max
            || preg_match($multiline ? '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/' : '/[\x00-\x1F\x7F]/', $value) === 1
        ) {
            self::invalid($field);
        }

        return $value;
    }

    public static function nullableText(mixed $value, string $field, int $max): ?string
    {
        return $value === null || is_string($value) && trim($value, " \t\n\r") === ''
            ? null
            : self::text($value, $field, $max);
    }

    public static function bilingual(mixed $value, string $field, int $max, bool $multiline = false): stdClass
    {
        $value = self::object($value, ['zh', 'en'], $field);

        return (object) [
            'zh' => self::text($value->zh, $field . '.zh', $max, $multiline),
            'en' => self::text($value->en, $field . '.en', $max, $multiline),
        ];
    }

    public static function isId(mixed $value): bool
    {
        return is_string($value) && preg_match('/\A[0-7][0-9A-HJKMNP-TV-Z]{25}\z/', $value) === 1;
    }

    public static function id(mixed $value, string $field): string
    {
        if (!is_string($value) || !self::isId($value)) {
            self::invalid($field);
        }

        return $value;
    }

    public static function phone(mixed $value, string $field): string
    {
        $phone = self::text($value, $field, 25);
        if (preg_match('/\A[0-9 +().-]{7,25}\z/', $phone) !== 1 || preg_match_all('/[0-9]/', $phone) < 7) {
            self::invalid($field);
        }

        return $phone;
    }

    public static function invalid(string $field): never
    {
        throw ValidationException::withMessages([$field => __('desk.invalid')]);
    }
}
