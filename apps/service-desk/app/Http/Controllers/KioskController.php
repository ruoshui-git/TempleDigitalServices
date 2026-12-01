<?php

namespace App\Http\Controllers;

use App\ServiceDesk\DeskError;
use App\ServiceDesk\DeskInput;
use App\ServiceDesk\DeskJson;
use App\ServiceDesk\Devices;
use App\ServiceDesk\KioskFiles;
use App\ServiceDesk\KioskProtocol;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Symfony\Component\HttpFoundation\Response;

final class KioskController
{
    public function shell(): Response
    {
        return response()->view('kiosk');
    }

    public function pair(Request $request): JsonResponse
    {
        $bucket = 'sd-pair:' . hash('sha256', (string) $request->ip());
        // Increment first so simultaneous requests cannot all pass the same check.
        if (RateLimiter::hit($bucket, 60) > 5) {
            $response = new DeskError('E-RATE')->render();
            $response->headers->set('Retry-After', (string) max(1, RateLimiter::availableIn($bucket)));

            return $response;
        }

        $input = DeskInput::object(DeskJson::read($request), ['code']);
        $code = is_string($input->code) ? strtoupper(trim($input->code, " \t\r\n")) : '';
        if (preg_match('/\A[' . Devices::ALPHABET . ']{8}\z/', $code) !== 1) {
            throw new DeskError('E-PAIR-CODE');
        }

        [$station, $token, $cookie] = Devices::pair($code);
        $response = response()->json(KioskProtocol::snapshot($token, $station));
        $response->headers->setCookie($cookie);

        return $response;
    }

    public function state(Request $request): JsonResponse
    {
        $station = Devices::heartbeat($request, Devices::fromRequest($request));
        $state = KioskProtocol::snapshot($request->cookie(Devices::COOKIE), $station);
        $response = response()->json($state);
        $response->setEtag(
            $station->public_id . '.' . $state['generation'] . '.' . ($state['revision'] ?? 0),
            weak: true,
        );
        $response->isNotModified($request);

        return $response;
    }

    public function draft(Request $request, string $screenId): JsonResponse
    {
        $draft = KioskProtocol::draft($request, $screenId);
        Devices::fromRequest($request);

        return response()->json($draft);
    }

    public function respond(Request $request, string $screenId): JsonResponse
    {
        return response()->json(KioskProtocol::respond($request, $screenId));
    }

    public function file(Request $request, string $id, string $slot): Response
    {
        return KioskFiles::serve($request, $id, $slot);
    }
}
