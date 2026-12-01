<?php

namespace App\CheckCollect\Data;

use Illuminate\Validation\ValidationException;

/** Scalar and object validation shared by the Check Collect request DTOs. */
// The related contract guards are kept together so their ordering is visible.
// @mago-expect lint:cyclomatic-complexity
final class Input
{
    public static function invalid(string $field): never
    {
        throw ValidationException::withMessages([$field => __('check_collect.invalid', ['attribute' => $field])]);
    }

    /**
     * @param list<string> $required
     * @param list<string> $optional
     * @return array<string, mixed>
     */
    public static function object(mixed $value, array $required, array $optional = [], string $field = 'body'): array
    {
        $keys = [...$required, ...$optional];
        if ($value instanceof \stdClass) {
            $value = (array) $value;
        }
        if (
            !is_array($value)
            || array_diff($required, array_keys($value)) !== []
            || array_diff(array_keys($value), $keys) !== []
        ) {
            self::invalid($field);
        }

        return $value;
    }

    public static function id(mixed $value, string $field): string
    {
        if (!is_string($value) || preg_match('/\A[0-7][0-9A-HJKMNP-TV-Z]{25}\z/', $value) !== 1) {
            self::invalid($field);
        }

        return $value;
    }

    public static function hash(mixed $value, string $field): string
    {
        if (!is_string($value) || preg_match('/\A[a-f0-9]{64}\z/', $value) !== 1) {
            self::invalid($field);
        }

        return $value;
    }

    public static function integer(mixed $value, string $field, int $min = 1, int $max = 9_007_199_254_740_991): int
    {
        if (!is_int($value) || $value < $min || $value > $max) {
            self::invalid($field);
        }

        return $value;
    }

    public static function bool(mixed $value, string $field): bool
    {
        if (!is_bool($value)) {
            self::invalid($field);
        }

        return $value;
    }

    public static function intent(mixed $value, string $field): void
    {
        if ($value !== true) {
            self::invalid($field);
        }
    }

    public static function text(mixed $value, string $field, int $max, bool $multiline = false): string
    {
        return self::optionalText($value, $field, $max, $multiline) ?? self::invalid($field);
    }

    public static function optionalText(mixed $value, string $field, int $max, bool $multiline = false): ?string
    {
        if ($value === null) {
            return null;
        }
        if (!is_string($value) || !mb_check_encoding($value, 'UTF-8')) {
            self::invalid($field);
        }

        $trimmed = preg_replace('/\A\s+|\s+\z/u', '', $value) ?? '';
        if (
            mb_strlen($trimmed) > $max
            || str_contains($trimmed, "\0")
            || !$multiline && preg_match('/\R/u', $trimmed) === 1
        ) {
            self::invalid($field);
        }

        return $trimmed === '' ? null : $trimmed;
    }

    public static function now(): string
    {
        return now()->utc()->format('Y-m-d H:i:s');
    }
}
