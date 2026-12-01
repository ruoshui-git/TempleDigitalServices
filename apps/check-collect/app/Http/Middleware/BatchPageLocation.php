<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class BatchPageLocation
{
    /** @param Closure(Request): Response $next */
    public function handle(Request $request, Closure $next, string $mode): Response
    {
        $response = $next($request);
        if ($mode === 'export') {
            // StartSession skips auxiliary requests when recording navigation history.
            $request->headers->set('X-Requested-With', 'XMLHttpRequest');
        } elseif ($request->isMethod('GET') && $response->isSuccessful() && !$request->prefetch()) {
            // Inertia navigation is also AJAX. Keep the workspace URL for the locale form.
            $request->session()->setPreviousUrl($request->fullUrl());
        }

        return $response;
    }
}
