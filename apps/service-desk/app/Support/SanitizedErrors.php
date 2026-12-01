<?php

namespace App\Support;

use ErrorException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use League\Flysystem\FilesystemException;
use PDOException;
use Symfony\Component\HttpFoundation\File\Exception\FileException;
use Throwable;

final class SanitizedErrors
{
    public static function report(Throwable $error): false
    {
        $id = (string) Str::ulid();
        $class = str_contains($error::class, '@anonymous') ? get_parent_class($error) : $error::class;
        $code = match (true) {
            $error instanceof QueryException => 'E-SQL',
            $error instanceof PDOException => 'E-PDO',
            $error instanceof FilesystemException, $error instanceof FileException => 'E-FILESYSTEM',
            str_starts_with($error->getMessage(), 'ZipArchive::') => 'E-ZIP',
            $error instanceof ValidationException => 'E-VALIDATION',
            default => 'E-UNEXPECTED',
        };

        if (app()->bound('request')) {
            request()->attributes->set('tds_error_id', $id);
        }

        try {
            Log::error('exception', ['error_id' => $id, 'class' => $class, 'code' => $code]);
        } catch (Throwable) {
            // The fallback carries only an opaque identifier even when storage is unavailable.
            error_log('TDS exception ' . $id);
        }

        return false;
    }

    /** @return list<array<string, string>> */
    public static function recent(): array
    {
        $path = config('logging.channels.security.handler_with.stream');
        if (!is_string($path) || !is_readable($path)) {
            return [];
        }

        try {
            $size = filesize($path);
            $tail = file_get_contents($path, offset: max(0, (int) $size - 32_768), length: 32_768);
        } catch (ErrorException) {
            return [];
        }

        if ($tail === false) {
            return [];
        }

        $result = [];
        foreach (array_reverse(explode("\n", $tail)) as $line) {
            $record = json_decode($line, true);
            $context = $record['context'] ?? null;
            $metadata = is_array($context) ? SensitiveDataRedactor::metadata($context) : [];
            if ($metadata !== []) {
                $result[] = $metadata;
            }

            if (count($result) === 10) {
                break;
            }
        }

        return $result;
    }
}
