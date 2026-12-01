<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class MemberRequest
{
    /** @param Closure(Request): Response $next */
    public function handle(Request $request, Closure $next): Response
    {
        if (!$request->isMethodSafe()) {
            $origin = $request->headers->get('Origin');
            $allowed = array_filter(array_map(trim(...), explode(',', (string) config('tds.member_origins'))));

            abort_unless($origin !== null && in_array($origin, $allowed, true), 403);
            abort_unless($request->headers->get('X-TDS-Client') === '1', 403);
            $type = strtolower(trim(explode(';', (string) $request->header('Content-Type'), 2)[0]));
            abort_unless(in_array($type, ['application/json', 'multipart/form-data'], true), 415);
        }

        $response = $next($request);
        $response->headers->set('Cache-Control', 'no-store');

        return $response;
    }
}
