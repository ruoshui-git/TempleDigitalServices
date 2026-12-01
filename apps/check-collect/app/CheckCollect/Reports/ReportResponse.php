<?php

namespace App\CheckCollect\Reports;

use App\CheckCollect\ContractError;
use App\CheckCollect\Data\PrivateFile;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\Response;

// Validation of the open file, conditional request and range precedes response headers.
// @mago-expect lint:cyclomatic-complexity
final class ReportResponse
{
    public const string CACHE = 'private, no-store';

    public static function file(Request $request, PrivateFile $file, string $filename): Response
    {
        return self::send($request, self::open($file), $file->mime, $filename, $file->sha256);
    }

    public static function temporary(Request $request, TemporaryExport $file, string $mime, string $name): Response
    {
        $stream = fopen($file->path, 'rb');
        if ($stream === false) {
            throw new \RuntimeException('Private export could not be opened.');
        }

        return self::send($request, $stream, $mime, $name, temporary: $file);
    }

    public static function path(PrivateFile $file): string
    {
        $disk = Storage::disk('local');
        $root = realpath($disk->path(''));
        $path = $file->path === null ? false : realpath($disk->path($file->path));
        if (
            $root === false
            || $path === false
            || !str_starts_with($path, $root . DIRECTORY_SEPARATOR)
            || !is_file($path)
        ) {
            ContractError::Scope->fail();
        }

        return $path;
    }

    /** @return resource */
    private static function open(PrivateFile $file)
    {
        $stream = fopen($file->bytes === null ? self::path($file) : 'php://temp', $file->bytes === null ? 'rb' : 'w+b');
        if ($stream === false) {
            ContractError::Scope->fail();
        }
        if ($file->bytes !== null) {
            fwrite($stream, $file->bytes);
            rewind($stream);
        }
        $hash = hash_init('sha256');
        hash_update_stream($hash, $stream);
        if (!hash_equals($file->sha256, hash_final($hash))) {
            fclose($stream);
            ContractError::Scope->fail();
        }
        rewind($stream);

        return $stream;
    }

    /** @param resource $stream */
    // @mago-expect lint:excessive-parameter-list
    private static function send(
        Request $request,
        $stream,
        string $mime,
        string $filename,
        ?string $sha = null,
        ?TemporaryExport $temporary = null,
    ): Response {
        try {
            $stat = fstat($stream);
            if ($stat === false) {
                ContractError::Scope->fail();
            }
            $size = $stat['size'];
            $headers = [
                'Cache-Control' => self::CACHE,
                'Content-Type' => $mime,
                'Content-Disposition' => 'attachment; filename="' . $filename . '"',
            ];
            $status = 200;
            $start = 0;
            $length = $size;
            if ($sha !== null) {
                $etag = '"' . $sha . '"';
                $headers += ['ETag' => $etag, 'Accept-Ranges' => 'bytes'];
                $candidate = response('', 200, $headers);
                if ($candidate->isNotModified($request)) {
                    return $candidate;
                }
                $range = $request->header('Range');
                $ifRange = $request->header('If-Range');
                if ($range !== null && ($ifRange === null || $ifRange === $etag)) {
                    $interval = self::range($range, $size);
                    if ($interval === null) {
                        return response()->json(
                            [
                                'error' => ['code' => 'E-RANGE', 'message' => __('batches.range')],
                            ],
                            416,
                            ['Content-Range' => "bytes */{$size}", 'Cache-Control' => self::CACHE],
                        );
                    }
                    [$start, $end] = $interval;
                    $length = $end - $start + 1;
                    $headers['Content-Range'] = "bytes {$start}-{$end}/{$size}";
                    $status = 206;
                }
            }
            $headers['Content-Length'] = (string) $length;
            if ($request->isMethod('HEAD')) {
                return response('', $status, $headers);
            }
            $response = response()->stream(
                static fn() => self::transfer($stream, $start, $length, $temporary),
                $status,
                $headers,
            );
            $stream = null;

            return $response;
        } finally {
            if ($stream !== null) {
                fclose($stream);
            }
        }
    }

    /** @param resource $stream */
    private static function transfer($stream, int $start, int $length, ?TemporaryExport $temporary): void
    {
        try {
            fseek($stream, $start);
            $output = fopen('php://output', 'wb');
            if ($output === false) {
                return;
            }
            try {
                stream_copy_to_stream($stream, $output, $length);
            } finally {
                fclose($output);
            }
        } finally {
            fclose($stream);
            $temporary?->remove();
        }
    }

    /** @return array{int, int}|null */
    private static function range(string $range, int $size): ?array
    {
        if ($size === 0 || preg_match('/\Abytes=([0-9]*)-([0-9]*)\z/i', $range, $parts) !== 1) {
            return null;
        }
        if ($parts[1] === '') {
            $length = min((int) $parts[2], $size);

            return $length > 0 ? [$size - $length, $size - 1] : null;
        }
        $start = (int) $parts[1];
        $end = $parts[2] === '' ? $size - 1 : min((int) $parts[2], $size - 1);

        return $start <= $end ? [$start, $end] : null;
    }
}
