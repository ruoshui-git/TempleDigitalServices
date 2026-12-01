<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class VerifySessionCsrf extends PreventRequestForgery
{
    protected $addHttpCookie = false;

    protected function hasValidOrigin($request): bool
    {
        return false;
    }

    /** @param Request $request */
    public function handle($request, Closure $next): Response
    {
        if ($request->isMethod('POST') && $request->routeIs('login.store')) {
            $request->merge(['remember' => false]);
        }

        $response = parent::handle($request, $next);
        // The session token can rotate during authentication or logout.
        $response->headers->set('X-CSRF-TOKEN', $request->session()->token());
        $response->headers->set('Cache-Control', 'private, no-store');

        return $response;
    }
}
