<?php

namespace App\ServiceDesk;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\Response;

// Range, conditional requests and streamed file handles have distinct guards.
// @mago-expect lint:cyclomatic-complexity
final class PrivateFileResponse
{
    /**
     * @param array{path: string, sha256: string, mime: string} $grant
     * @param Closure(): void $reauthorize
     */
    public static function serve(
        Request $request,
        string $id,
        array $grant,
        Closure $reauthorize,
        ?string $downloadName = null,
    ): Response {
        $stream = self::open($grant['path']);
        try {
            $stat = fstat($stream);
            $hasher = hash_init('sha256');
            hash_update_stream($hasher, $stream);
            $actual = hash_final($hasher);
            $reauthorize();
            if ($stat === false || !hash_equals($grant['sha256'], $actual)) {
                throw new DeskError('E-SCOPE');
            }

            $ifRange = $request->header('If-Range');
            $etag = $downloadName === null ? null : '"' . $actual . '"';
            if ($etag !== null) {
                $conditional = response('', 200, ['ETag' => $etag, 'Cache-Control' => 'private, no-store']);
                if ($conditional->isNotModified($request)) {
                    return $conditional;
                }
            }
            $range = $ifRange === null || $ifRange === $etag ? $request->header('Range') : null;
            $interval = ByteRange::startAndLength($range, $stat['size']);
            if ($interval === null) {
                $response = new DeskError('E-RANGE')->render();
                $response->headers->set('Content-Range', 'bytes */' . $stat['size']);

                return $response;
            }

            $headers = self::headers($id, $grant['mime'], $interval);
            if ($downloadName !== null) {
                $headers['Content-Disposition'] = 'attachment; filename="' . $downloadName . '"';
                $headers['ETag'] = $etag;
            }
            $status = $range === null ? 200 : 206;
            if ($status === 206) {
                $headers['Content-Range'] = sprintf(
                    'bytes %d-%d/%d',
                    $interval->start,
                    $interval->start + $interval->length - 1,
                    $stat['size'],
                );
            }
            if ($request->isMethod('HEAD')) {
                return response('', $status, $headers);
            }

            $response = self::stream($stream, $interval, $status, $headers);
            $stream = null; // The response callback owns this open handle.

            return $response;
        } finally {
            if ($stream !== null) {
                fclose($stream);
            }
        }
    }

    /** @return resource */
    private static function open(string $file)
    {
        $root = realpath(Storage::disk('local')->path(''));
        $path = $root === false ? false : realpath($root . DIRECTORY_SEPARATOR . $file);
        if ($path === false || !str_starts_with($path, $root . DIRECTORY_SEPARATOR) || !is_file($path)) {
            throw new DeskError('E-SCOPE');
        }
        $stream = fopen($path, 'rb');
        if ($stream === false) {
            throw new DeskError('E-SCOPE');
        }

        return $stream;
    }

    /** @return array<string, string> */
    private static function headers(string $id, string $mime, ByteRange $interval): array
    {
        $extension = match ($mime) {
            'image/png' => 'png',
            'image/jpeg' => 'jpg',
            default => 'pdf',
        };

        return [
            'Content-Type' => $mime,
            'Content-Disposition' => 'inline; filename="document-' . $id . '.' . $extension . '"',
            'Cache-Control' => 'private, no-store',
            'Accept-Ranges' => 'bytes',
            'Content-Length' => (string) $interval->length,
        ];
    }

    /**
     * @param resource $stream
     * @param array<string, string> $headers
     */
    private static function stream($stream, ByteRange $interval, int $status, array $headers): Response
    {
        fseek($stream, $interval->start);

        return response()->stream(
            static function () use ($stream, $interval): void {
                try {
                    $output = fopen('php://output', 'wb');
                    if ($output !== false) {
                        try {
                            stream_copy_to_stream($stream, $output, $interval->length);
                        } finally {
                            fclose($output);
                        }
                    }
                } finally {
                    fclose($stream);
                }
            },
            $status,
            $headers,
        );
    }
}
