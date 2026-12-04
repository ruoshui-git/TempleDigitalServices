<?php

namespace App\Http\Middleware;

use App\ServiceDesk\ExternalOrigins;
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
        $workers = $kiosk ? "'self'" : "'self' blob:";
        $response = $next($request);

        $response->headers->set('Content-Security-Policy', implode('; ', [
            "default-src 'self'",
            "script-src 'self' 'nonce-{$nonce}'",
            "style-src 'self' 'nonce-{$nonce}'",
            "style-src-attr 'unsafe-inline'",
            "img-src 'self' data: blob:",
            "worker-src {$workers}",
            "manifest-src 'self'",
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
        $origins = ExternalOrigins::frameOrigins();

        return $origins === [] ? "'none'" : implode(' ', $origins);
    }
}
