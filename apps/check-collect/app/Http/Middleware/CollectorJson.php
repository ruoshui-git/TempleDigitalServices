<?php

namespace App\Http\Middleware;

use App\Policies\CheckCollectPolicy;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class CollectorJson
{
    /** @param Closure(Request): Response $next */
    public function handle(Request $request, Closure $next): Response
    {
        $request->headers->set('Accept', 'application/json');
        CheckCollectPolicy::staff($request->user());

        return $next($request);
    }
}
