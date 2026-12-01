<?php

namespace App\Http\Controllers;

use App\ServiceDesk\DeskError;
use App\ServiceDesk\DeskInput;
use App\ServiceDesk\DeskJson;
use App\ServiceDesk\Devices;
use App\ServiceDesk\KioskFiles;
use App\ServiceDesk\KioskProtocol;
use App\ServiceDesk\PairingAttempts;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class KioskController
{
    public function shell(): Response
    {
        return response()->view('kiosk');
    }

    public function pair(Request $request): JsonResponse
    {
        $retryAfter = PairingAttempts::record((string) $request->ip());
        if ($retryAfter !== null) {
            $response = new DeskError('E-RATE')->render();
            $response->headers->set('Retry-After', (string) $retryAfter);

            return $response;
        }

        $input = DeskInput::object(DeskJson::read($request), ['code']);
        $code = is_string($input->code) ? strtoupper(trim($input->code, " \t\r\n")) : '';
        if (preg_match('/\A[' . Devices::ALPHABET . ']{8}\z/', $code) !== 1) {
            throw new DeskError('E-PAIR-CODE');
        }

        [$station, $token, $cookie] = Devices::pair($code);
        $state = KioskProtocol::snapshot($token, $station);
        $response = self::snapshotResponse($station->public_id, $state);
        $response->headers->setCookie($cookie);

        return $response;
    }

    public function state(Request $request): JsonResponse
    {
        $station = Devices::heartbeat($request, Devices::fromRequest($request));
        $state = KioskProtocol::snapshot($request->cookie(Devices::COOKIE), $station);
        $response = self::snapshotResponse($station->public_id, $state);
        $response->isNotModified($request);

        return $response;
    }

    /** @param array<string, mixed> $state */
    private static function snapshotResponse(string $workstationId, array $state): JsonResponse
    {
        return response()
            ->json($state)
            ->setEtag($workstationId . '.' . $state['generation'] . '.' . ($state['revision'] ?? 0), weak: true);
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
