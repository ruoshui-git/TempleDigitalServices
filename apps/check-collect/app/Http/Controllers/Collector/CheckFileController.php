<?php

namespace App\Http\Controllers\Collector;

use App\CheckCollect\ContractError;
use App\CheckCollect\Data\Input;
use App\CheckCollect\Data\PrivateFile;
use App\CheckCollect\Services\FileAccess;
use App\Policies\CheckCollectPolicy;
use App\Support\Tx;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

// Authorization, representation selection, and HTTP byte ranges share this file boundary.
// @mago-expect lint:cyclomatic-complexity
final class CheckFileController
{
    public function __invoke(Request $request, string $id, string $slot, FileAccess $files): Response
    {
        $id = CheckController::scopeId($id);
        CheckCollectPolicy::check($request->user(), $id, directFile: true);
        try {
            $query = Input::object($request->query(), ['version'], ['hash'], 'query');
            $version = CheckRequest::decimal($query['version'], 'version');
            $hash = array_key_exists('hash', $query) ? Input::hash($query['hash'], 'hash') : null;
        } catch (ValidationException $error) {
            if ($request->expectsJson()) {
                throw $error;
            }
            abort(422, (string) __('collector.invalid_query'));
        }
        $select = static fn(): PrivateFile => $files->direct($request->user(), $id, $version, $slot, $hash);
        $file = Tx::read($select);
        $bytes = $file->bytes ?? ($file->path === null ? null : Storage::disk('local')->get($file->path));
        if ($bytes === null || !hash_equals($file->sha256, hash('sha256', $bytes))) {
            ContractError::Scope->fail();
        }
        // Recheck batch visibility and the selected bytes before sending file headers.
        $selected = Tx::read($select);
        if ($file->sha256 !== $selected->sha256 || $file->path !== $selected->path) {
            ContractError::Scope->fail();
        }
        $extension = match ($file->mime) {
            'image/jpeg' => 'jpg',
            'image/png' => 'png',
            default => 'json',
        };
        $response = response($bytes, 200, [
            'Content-Type' => $file->mime,
            'Content-Disposition' => 'attachment; filename="' . $slot . '.' . $extension . '"',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
            'Accept-Ranges' => 'bytes',
            'Content-Length' => (string) strlen($bytes),
        ])->setEtag($file->sha256);
        if ($response->isNotModified($request)) {
            return $response;
        }

        return $request->isMethod('GET') ? self::range($request, $response, $bytes) : $response;
    }

    private static function range(Request $request, Response $response, string $bytes): Response
    {
        $range = $request->headers->get('Range');
        $ifRange = $request->headers->get('If-Range');
        if ($range === null || $ifRange !== null && $ifRange !== $response->getEtag()) {
            return $response;
        }

        $length = strlen($bytes);
        if (
            preg_match('/\Abytes=([0-9]*)-([0-9]*)\z/', $range, $parts) === 1
            && ($parts[1] !== '' || $parts[2] !== '')
        ) {
            $start = $parts[1] === '' ? max(0, $length - (int) $parts[2]) : (int) $parts[1];
            $end = $parts[1] === '' || $parts[2] === '' ? $length - 1 : min($length - 1, (int) $parts[2]);
            if ($start <= $end) {
                $count = $end - $start + 1;
                $response->headers->set('Content-Range', "bytes {$start}-{$end}/{$length}");
                $response->headers->set('Content-Length', (string) $count);

                return $response->setStatusCode(206)->setContent(substr($bytes, $start, $count));
            }
        }

        return response('', 416, ['Content-Range' => "bytes */{$length}", 'Cache-Control' => 'private, no-store']);
    }
}
