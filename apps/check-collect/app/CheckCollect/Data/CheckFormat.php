<?php

namespace App\CheckCollect\Data;

use DateTimeImmutable;

/** Scalar and object validation shared by the Check Collect request DTOs. */
final class CheckFormat
{
    public static function checkNumber(mixed $value): string
    {
        $number = Input::text($value, 'check_number', 15);
        if (preg_match('/\A[0-9]{1,15}\z/', $number) !== 1) {
            Input::invalid('check_number');
        }

        return $number;
    }

    public static function numberSort(string $number): string
    {
        $digits = ltrim($number, '0');
        $digits = $digits === '' ? '0' : $digits;

        return (
            str_pad((string) strlen($digits), 2, '0', STR_PAD_LEFT) . str_pad($digits, 15, '0', STR_PAD_LEFT) . $number
        );
    }

    public static function checkDate(mixed $value): string
    {
        if (
            !is_string($value)
            || preg_match('/\A[0-9]{4}-[0-9]{2}-[0-9]{2}\z/', $value) !== 1
            || (DateTimeImmutable::createFromFormat('!Y-m-d', $value) ?: null)?->format('Y-m-d') !== $value
            || str_starts_with($value, '0000')
        ) {
            Input::invalid('check_date');
        }

        return $value;
    }

    public static function cents(mixed $value): int
    {
        $text = Input::text($value, 'amount', 10);
        if (preg_match('/\A([0-9]{1,7})(?:\.([0-9]{1,2}))?\z/', $text, $parts) !== 1) {
            Input::invalid('amount');
        }
        $cents = ((int) $parts[1] * 100) + (int) str_pad($parts[2] ?? '', 2, '0');

        return Input::integer($cents, 'amount', max: 100_000_000);
    }

    public static function decimal(int $cents): string
    {
        return sprintf('%d.%02d', intdiv($cents, 100), $cents % 100);
    }
}
