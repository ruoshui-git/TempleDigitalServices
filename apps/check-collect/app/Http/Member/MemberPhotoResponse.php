<?php

namespace App\Http\Member;

use App\CheckCollect\ContractError;
use App\CheckCollect\Data\PrivateFile;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class MemberPhotoResponse
{
    public static function make(Request $request, PrivateFile $file): Response
    {
        $bytes = $file->bytes ?? ContractError::Scope->fail();
        $length = strlen($bytes);
        $response = response($bytes, headers: [
            'Content-Type' => $file->mime,
            'Content-Disposition' => 'inline',
            'Content-Length' => (string) $length,
            'Accept-Ranges' => 'bytes',
        ])->setEtag($file->sha256);
        if ($response->isNotModified($request)) {
            return $response;
        }

        $range = $request->header('Range');
        $ifRange = $request->header('If-Range', $response->getEtag());
        if ($range === null || $ifRange !== $response->getEtag() || !$request->isMethod('GET')) {
            return $response;
        }

        $positions = self::positions($range, $length);
        if ($positions === null) {
            return $response;
        }
        if ($positions === []) {
            return response('', ContractError::Range->status(), ['Content-Range' => "bytes */{$length}"]);
        }
        [$start, $end] = $positions;

        $count = $end - $start + 1;
        $response->headers->set('Content-Range', "bytes {$start}-{$end}/{$length}");
        $response->headers->set('Content-Length', (string) $count);

        return $response->setStatusCode(206)->setContent(substr($bytes, $start, $count));
    }

    /** @return array{int,int}|array{}|null */
    private static function positions(string $range, int $length): ?array
    {
        if (!str_starts_with(strtolower($range), 'bytes=')) {
            return null;
        }
        $satisfiable = [];
        foreach (explode(',', substr($range, 6)) as $interval) {
            $positions = self::interval(trim($interval), $length);
            if ($positions === null) {
                return null;
            }
            [$start, $end] = $positions;
            if ($start < $length && $start <= $end) {
                $satisfiable[] = $positions;
            }
        }

        // A request with multiple satisfiable intervals may receive the full photo.
        return match (count($satisfiable)) {
            0 => [],
            1 => $satisfiable[0],
            default => null,
        };
    }

    /** @return array{int,int}|null */
    private static function interval(string $interval, int $length): ?array
    {
        if (preg_match('/\A(?:([0-9]+)-([0-9]*)|-([0-9]+))\z/', $interval, $parts) !== 1) {
            return null;
        }
        if (count($parts) === 4) {
            return [max(0, $length - (int) $parts[3]), $length - 1];
        }

        return [(int) $parts[1], $parts[2] === '' ? $length - 1 : min($length - 1, (int) $parts[2])];
    }
}
