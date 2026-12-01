<?php

namespace App\CheckCollect\Services;

use Closure;
use ErrorException;
use RuntimeException;

/** Protects render directories even when a long-running render loses its database lease. */
final class RenderActivity
{
    /** @param Closure(): void $render */
    public static function run(string $path, Closure $render): void
    {
        $marker = self::marker($path);
        $file = fopen($marker, 'c+b');
        if ($file === false) {
            throw new RuntimeException('Unable to create private render lock.');
        }
        try {
            if (!flock($file, LOCK_EX)) {
                throw new RuntimeException('Unable to lock private render directory.');
            }
            $render();
        } finally {
            fclose($file);
            if (is_file($marker)) {
                unlink($marker);
            }
        }
    }

    public static function active(string $path): bool
    {
        $marker = self::marker($path);
        if (!is_file($marker)) {
            return false;
        }
        try {
            $file = fopen($marker, 'r+b');
        } catch (ErrorException) {
            return is_file($marker);
        }
        if ($file === false) {
            return is_file($marker);
        }

        try {
            return !flock($file, LOCK_EX | LOCK_NB);
        } finally {
            fclose($file);
        }
    }

    private static function marker(string $path): string
    {
        return dirname($path) . DIRECTORY_SEPARATOR . 'render.lock';
    }
}
