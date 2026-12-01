<?php

namespace App\CheckCollect\Services;

use SensitiveParameter;

/** Reads only the orientation tag from an embedded EXIF TIFF header. */
// @mago-expect lint:cyclomatic-complexity
final class JpegOrientation
{
    public static function read(#[SensitiveParameter] string $jpeg): int
    {
        $length = strlen($jpeg);
        $offset = 2;
        while (($offset + 4) <= $length && $jpeg[$offset] === "\xFF") {
            $marker = ord($jpeg[++$offset]);
            if ($marker === 0xFF) {
                continue;
            }
            $offset++;
            if ($marker === 0xDA || $marker === 0xD9) {
                break;
            }
            if ($marker === 0x01 || $marker >= 0xD0 && $marker <= 0xD7) {
                continue;
            }
            $size = self::short($jpeg, $offset, false);
            if ($size < 2 || ($offset + $size) > $length) {
                break;
            }
            if ($marker === 0xE1 && $size >= 16 && substr($jpeg, $offset + 2, 6) === "Exif\0\0") {
                return self::tiff(substr($jpeg, $offset + 8, $size - 8));
            }
            $offset += $size;
        }

        return 1;
    }

    private static function tiff(#[SensitiveParameter] string $data): int
    {
        $little = match (substr($data, 0, 2)) {
            'II' => true,
            'MM' => false,
            default => null,
        };
        if ($little === null || self::short($data, 2, $little) !== 42) {
            return 1;
        }
        $directory = self::long($data, 4, $little);
        $length = strlen($data);
        if ($directory < 8 || ($directory + 2) > $length) {
            return 1;
        }
        $entries = self::short($data, $directory, $little);
        $offset = $directory + 2;
        for ($index = 0; $index < $entries && ($offset + 12) <= $length; $index++, $offset += 12) {
            if (
                self::short($data, $offset, $little) === 0x0112
                && self::short($data, $offset + 2, $little) === 3
                && self::long($data, $offset + 4, $little) === 1
            ) {
                $orientation = self::short($data, $offset + 8, $little);

                return $orientation >= 1 && $orientation <= 8 ? $orientation : 1;
            }
        }

        return 1;
    }

    private static function short(#[SensitiveParameter] string $bytes, int $offset, bool $little): int
    {
        return unpack($little ? 'v' : 'n', $bytes, $offset)[1] ?? 0;
    }

    private static function long(#[SensitiveParameter] string $bytes, int $offset, bool $little): int
    {
        return unpack($little ? 'V' : 'N', $bytes, $offset)[1] ?? 0;
    }
}
