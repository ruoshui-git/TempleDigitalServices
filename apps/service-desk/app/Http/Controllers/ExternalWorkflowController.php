<?php

namespace App\Http\Controllers;

use App\Http\Middleware\DeskStaff;
use App\ServiceDesk\DeskInput;
use App\ServiceDesk\DeskJson;
use App\ServiceDesk\ExternalWorkflow;
use App\ServiceDesk\Sessions;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class ExternalWorkflowController
{
    public function launch(Request $request, string $screenId): JsonResponse
    {
        return response()->json(ExternalWorkflow::kiosk($request, $screenId, launch: true));
    }

    public function requestReturn(Request $request, string $screenId): JsonResponse
    {
        return response()->json(ExternalWorkflow::kiosk($request, $screenId, launch: false));
    }

    public function complete(Request $request, string $id): JsonResponse
    {
        $actor = DeskStaff::actor($request);
        Sessions::session($actor, $id);
        $input = DeskInput::object(DeskJson::read($request), ['expected_revision', 'reason', 'screen_id']);

        return response()->json(ExternalWorkflow::complete($actor, $id, $input));
    }
}
