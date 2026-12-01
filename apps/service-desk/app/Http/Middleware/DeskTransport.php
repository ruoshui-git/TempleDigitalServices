<?php

namespace App\Http\Middleware;

use App\ServiceDesk\DeskError;
use App\Support\Locale;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\App;
use Symfony\Component\HttpFoundation\Response;

final class DeskTransport
{
    /** @param Closure(Request): Response $next */
    public function handle(Request $request, Closure $next): Response
    {
        $cookie = $request->cookie(Locale::COOKIE);
        $locale = is_string($cookie) ? Locale::tryFrom($cookie) : null;
        App::setLocale(($locale ?? Locale::Chinese)->laravel());

        if (!$request->isSecure()) {
            throw new DeskError('E-SCOPE');
        }

        return $next($request);
    }
}
