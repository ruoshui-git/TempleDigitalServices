<?php

namespace App\ServiceDesk;

final class ByteRange
{
    public static function startAndLength(?string $header, int $size): ?self
    {
        if ($header === null) {
            return new self(0, $size);
        }
        if (
            $size === 0
            || preg_match('/\Abytes=([0-9]*)-([0-9]*)\z/i', $header, $parts) !== 1
            || $parts[1] === '' && $parts[2] === ''
        ) {
            return null;
        }

        if ($parts[1] === '') {
            $length = min((int) $parts[2], $size);

            return $length === 0 ? null : new self($size - $length, $length);
        }
        $start = (int) $parts[1];
        $end = $parts[2] === '' ? $size - 1 : min((int) $parts[2], $size - 1);

        return $start > $end ? null : new self($start, $end - $start + 1);
    }

    private function __construct(
        public readonly int $start,
        public readonly int $length,
    ) {}
}
