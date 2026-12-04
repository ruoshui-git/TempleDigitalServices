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

        $policy = $request->is('kiosk-offline.html')
            // Allow only the inline blocks in the fixed offline HTML file.
            ? "default-src 'none'; connect-src 'self'; base-uri 'none'; form-action 'none'; frame-ancestors 'none'; "
            . "script-src 'sha256-PGaoqMK8J6jc0NbDN2Q1OmRsjojB1lwXeJvd87hh8ZM='; "
            . "style-src 'sha256-qXAH7g6xeDPTTR5wOhb9TR98Bs9Nm0b0fz1LhqTM/Sk='"
            : implode('; ', [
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
            ]);
        $response->headers->set('Content-Security-Policy', $policy);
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
