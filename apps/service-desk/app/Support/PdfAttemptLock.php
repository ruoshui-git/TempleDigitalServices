<?php

namespace App\Support;

use ErrorException;
use RuntimeException;

/** Protects an attempt even when the idempotency lease expires during publication. */
final class PdfAttemptLock
{
    public const string FILE = 'render.lock';

    /** @return resource */
    public static function acquire(string $marker)
    {
        $file = self::open($marker, 'x+b');
        if ($file === false) {
            throw new RuntimeException('Could not create the private PDF lock.');
        }
        if (!flock($file, LOCK_EX)) {
            fclose($file);
            throw new RuntimeException('Could not lock the private PDF attempt.');
        }

        return $file;
    }

    public static function active(string $marker): bool
    {
        if (!file_exists($marker) && !is_link($marker)) {
            return false;
        }
        if (is_link($marker) || !is_file($marker) || realpath($marker) !== $marker) {
            return true;
        }

        $file = self::open($marker, 'r+b');
        if ($file === false) {
            return true;
        }
        try {
            return !flock($file, LOCK_EX | LOCK_NB);
        } finally {
            fclose($file);
        }
    }

    /** @return resource|false */
    private static function open(string $marker, string $mode)
    {
        try {
            return fopen($marker, $mode);
        } catch (ErrorException) {
            return false;
        }
    }
}
