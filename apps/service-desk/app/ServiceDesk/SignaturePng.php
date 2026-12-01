<?php

namespace App\ServiceDesk;

use GdImage;
use RuntimeException;
use SensitiveParameter;

// Encoding, bounds and visible-ink checks reject different invalid inputs.
// @mago-expect lint:cyclomatic-complexity
final class SignaturePng
{
    private const int MAX_BYTES = 512 * 1024;
    private const int MAX_DIMENSION = 2048;

    public static function decode(#[SensitiveParameter] string $base64): string
    {
        if (strlen($base64) > (4 * (int) ceil(self::MAX_BYTES / 3))) {
            throw new DeskError('E-SIGNATURE');
        }
        $raw = base64_decode($base64, true);
        if ($raw === false || $raw === '' || strlen($raw) > self::MAX_BYTES || base64_encode($raw) !== $base64) {
            throw new DeskError('E-SIGNATURE');
        }

        return $raw;
    }

    /** Re-encode the certificate image so only pixels influence its rendering. */
    public static function forCertificate(#[SensitiveParameter] string $raw): string
    {
        $image = self::read($raw);
        imagesavealpha($image, true);
        ob_start();
        try {
            if (!imagepng($image)) {
                throw new RuntimeException('Could not encode certificate image.');
            }
            $png = ob_get_contents();
            if ($png === false) {
                throw new RuntimeException('Could not read certificate image.');
            }

            return $png;
        } finally {
            ob_end_clean();
        }
    }

    private static function read(#[SensitiveParameter] string $raw): GdImage
    {
        set_error_handler(static fn() => throw new DeskError('E-SIGNATURE'), E_WARNING | E_NOTICE);
        try {
            $size = getimagesizefromstring($raw);
            if (
                $size === false
                || $size[2] !== IMAGETYPE_PNG
                || $size[0] < 1
                || $size[0] > self::MAX_DIMENSION
                || $size[1] < 1
                || $size[1] > self::MAX_DIMENSION
            ) {
                throw new DeskError('E-SIGNATURE');
            }
            $image = imagecreatefromstring($raw);
            if ($image === false || !self::hasInk($image, $size[0], $size[1])) {
                throw new DeskError('E-SIGNATURE');
            }

            return $image;
        } finally {
            restore_error_handler();
        }
    }

    private static function hasInk(GdImage $image, int $width, int $height): bool
    {
        if (!imageistruecolor($image) && !imagepalettetotruecolor($image)) {
            return false;
        }
        $reference = self::onPaper((int) imagecolorat($image, 0, 0));
        for ($y = 0; $y < $height; $y++) {
            for ($x = 0; $x < $width; $x++) {
                $pixel = self::onPaper((int) imagecolorat($image, $x, $y));
                if (
                    (abs($pixel[0] - $reference[0]) + abs($pixel[1] - $reference[1]) + abs($pixel[2] - $reference[2]))
                    >= 24
                ) {
                    return true;
                }
            }
        }

        return false;
    }

    /** @return array{float, float, float} */
    private static function onPaper(int $pixel): array
    {
        $opacity = 1 - ((($pixel >> 24) & 127) / 127);

        return [
            255 - ((255 - (($pixel >> 16) & 255)) * $opacity),
            255 - ((255 - (($pixel >> 8) & 255)) * $opacity),
            255 - ((255 - ($pixel & 255)) * $opacity),
        ];
    }
}
