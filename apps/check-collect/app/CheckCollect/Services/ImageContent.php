<?php

namespace App\CheckCollect\Services;

use App\CheckCollect\ContractError;
use ErrorException;
use GdImage;
use RuntimeException;
use SensitiveParameter;

// The related contract guards are kept together so their ordering is visible.
// @mago-expect lint:cyclomatic-complexity
final class ImageContent
{
    private const int MIN_INK_CONTRAST = 16;

    /**
     * @return array{width: int, height: int, bytes: string}
     */
    public static function normalizePhoto(#[SensitiveParameter] string $raw): array
    {
        if (strlen($raw) > (8 * 1024 * 1024)) {
            ContractError::ImageSize->fail();
        }
        $size = self::inspect($raw);
        if ($size === false || !in_array($size[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP], true)) {
            ContractError::ImageFormat->fail();
        }
        if (min($size[0], $size[1]) < 900 || $size[0] > intdiv(24_000_000, $size[1])) {
            ContractError::ImageResolution->fail();
        }
        $source = self::decode($raw, ContractError::ImageFormat);
        if ($size[2] === IMAGETYPE_JPEG) {
            $source = self::orient($source, $raw);
        }
        $width = imagesx($source);
        $height = imagesy($source);
        $canvas = imagecreatetruecolor($width, $height);
        if ($canvas === false) {
            throw new RuntimeException('Unable to allocate a photo canvas.');
        }
        imagefill($canvas, 0, 0, 0xFFFFFF);
        imagecopy($canvas, $source, 0, 0, 0, 0, $width, $height);
        ob_start();
        try {
            if (!imagejpeg($canvas, quality: 85)) {
                throw new RuntimeException('Unable to normalize photo.');
            }
            $jpeg = (string) ob_get_contents();
        } finally {
            ob_end_clean();
        }

        return ['width' => $width, 'height' => $height, 'bytes' => $jpeg];
    }

    private static function orient(GdImage $image, #[SensitiveParameter] string $raw): GdImage
    {
        $orientation = JpegOrientation::read($raw);
        if (in_array($orientation, [2, 5, 7], true)) {
            imageflip($image, IMG_FLIP_HORIZONTAL);
        }
        if ($orientation === 4) {
            imageflip($image, IMG_FLIP_VERTICAL);
        }
        $angle = match ($orientation) {
            3 => 180,
            5, 8 => 90,
            6, 7 => -90,
            default => 0,
        };

        return ($angle === 0 ? $image : imagerotate($image, $angle, 0xFFFFFF)) ?: ContractError::ImageFormat->fail();
    }

    public static function signature(#[SensitiveParameter] string $bytes): void
    {
        $size = self::inspect($bytes);
        if ($size === false || $size[2] !== IMAGETYPE_PNG || max($size[0], $size[1]) > 2048) {
            ContractError::Signature->fail();
        }
        $image = self::decode($bytes, ContractError::Signature);
        if (!imageistruecolor($image)) {
            imagepalettetotruecolor($image);
        }

        for ($y = 0; $y < $size[1]; $y++) {
            for ($x = 0; $x < $size[0]; $x++) {
                $pixel = imagecolorat($image, $x, $y);
                // After compositing on white, at least one channel must show visible ink.
                $opacity = 127 - (($pixel >> 24) & 127);
                $darkest = min(($pixel >> 16) & 255, ($pixel >> 8) & 255, $pixel & 255);
                if (($opacity * (255 - $darkest)) >= (127 * self::MIN_INK_CONTRAST)) {
                    return;
                }
            }
        }
        ContractError::Signature->fail();
    }

    /** @return array<int|string, int|string>|false */
    private static function inspect(#[SensitiveParameter] string $bytes): array|false
    {
        try {
            return getimagesizefromstring($bytes);
        } catch (ErrorException) {
            return false;
        }
    }

    private static function decode(#[SensitiveParameter] string $bytes, ContractError $error): GdImage
    {
        try {
            $image = imagecreatefromstring($bytes);
        } catch (ErrorException) {
            $error->fail();
        }

        return $image === false ? $error->fail() : $image;
    }
}
