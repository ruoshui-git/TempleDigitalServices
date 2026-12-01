<?php

namespace App\ServiceDesk;

use App\Support\Tx;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class KioskFiles
{
    public static function serve(Request $request, string $id, string $slot): Response
    {
        $station = Devices::fromRequest($request);
        $query = $request->server('QUERY_STRING');
        if (
            !DeskInput::isId($id)
            || !is_string($query)
            || preg_match('/\Ageneration=(0|[1-9][0-9]{0,15})\z/', $query, $matches) !== 1
            || (int) $matches[1] > DeskInput::MAX_SAFE_INTEGER
        ) {
            throw new DeskError('E-SCOPE');
        }

        $generation = (int) $matches[1];
        $grant = KioskDocumentGrant::resolve($station, $generation, $id, $slot);

        return PrivateFileResponse::serve($request, $id, $grant, static function () use (
            $request,
            $station,
            $generation,
            $id,
            $slot,
            $grant,
        ): void {
            Tx::write(static function () use ($request, $station, $generation, $id, $slot, $grant): void {
                $fresh = Devices::resolve($request->cookie(Devices::COOKIE), $station->id);
                if (KioskDocumentGrant::resolve($fresh, $generation, $id, $slot) !== $grant) {
                    throw new DeskError('E-SCOPE');
                }
            });
        });
    }
}
