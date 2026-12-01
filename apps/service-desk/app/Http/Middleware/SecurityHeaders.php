<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Vite;
use Symfony\Component\HttpFoundation\Response;

final class SecurityHeaders
{
    /** @param Closure(Request): Response $next */
    public function handle(Request $request, Closure $next): Response
    {
        $nonce = Vite::useCspNonce();
        $kiosk = $request->is('kiosk');
        $ancestors = $kiosk ? "'self'" : "'none'";
        $frames = $kiosk ? $this->frameOrigins() : "'none'";
        $response = $next($request);

        $response->headers->set('Content-Security-Policy', implode('; ', [
            "default-src 'self'",
            "script-src 'self' 'nonce-{$nonce}'",
            "style-src 'self' 'nonce-{$nonce}'",
            "style-src-attr 'unsafe-inline'",
            "img-src 'self' data: blob:",
            "worker-src 'self' blob:",
            "object-src 'none'",
            "base-uri 'none'",
            "form-action 'self'",
            "frame-src {$frames}",
            "frame-ancestors {$ancestors}",
        ]));
        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->headers->set('X-Frame-Options', $kiosk ? 'SAMEORIGIN' : 'DENY');
        $response->headers->set('Referrer-Policy', 'no-referrer');
        $response->headers->set('Permissions-Policy', 'camera=(), microphone=(), geolocation=()');

        return $response;
    }

    private function frameOrigins(): string
    {
        $origins = array_filter(
            array_map(trim(...), explode(',', (string) config('tds.frame_origins'))),
            static fn(string $origin): bool => (
                preg_match('~^https?://(?:[A-Za-z0-9.-]+|\[[A-Fa-f0-9:]+\])(?::[0-9]{1,5})?$~D', $origin) === 1
            ),
        );

        return $origins === [] ? "'none'" : implode(' ', $origins);
    }
}
