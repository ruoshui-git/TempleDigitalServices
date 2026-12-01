<?php

namespace App\Http\Middleware;

use App\ServiceDesk\Devices;
use App\ServiceDesk\KioskProtocol;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class KioskDevice
{
    /** @param Closure(Request): Response $next */
    public function handle(Request $request, Closure $next): Response
    {
        $station = Devices::fromRequest($request);
        $response = $next($request);
        // Exception rendering happens inside Laravel's routing pipeline. Recheck
        // device authority before letting an error snapshot leave that pipeline.
        if ($response instanceof JsonResponse && $response->getStatusCode() === 409) {
            $body = $response->getData(true);
            if (($body['error']['snapshot'] ?? null) !== null) {
                $current = Devices::resolve($request->cookie(Devices::COOKIE), $station->id);
                $body['error']['snapshot'] = KioskProtocol::snapshot($request->cookie(Devices::COOKIE), $current);
                $response->setData($body);
            }
        }

        return $response;
    }
}
