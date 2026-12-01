<?php

namespace App\Http\Controllers;

use App\Http\Middleware\DeskStaff;
use App\ServiceDesk\DeskInput;
use App\ServiceDesk\DeskJson;
use App\ServiceDesk\DeskState;
use App\ServiceDesk\PresentationInput;
use App\ServiceDesk\Presentations;
use App\ServiceDesk\SessionInput;
use App\ServiceDesk\Sessions;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class DeskSessionController
{
    public function end(Request $request, string $id): JsonResponse
    {
        $actor = DeskStaff::actor($request);
        Sessions::session($actor, $id);
        $input = DeskInput::object(DeskJson::read($request), ['expected_revision', 'reason']);

        return response()->json(Sessions::end(
            $actor,
            $id,
            SessionInput::revision($input),
            SessionInput::reason($input),
        ));
    }

    public function present(Request $request, string $id): JsonResponse
    {
        $actor = DeskStaff::actor($request);
        Sessions::session($actor, $id);
        $input = DeskJson::read($request);
        $type = PresentationInput::read($input);
        $input->expected_revision = SessionInput::revision($input);
        $input->reason = SessionInput::reason($input);

        return response()->json(Presentations::show($actor, $id, $type, $input));
    }

    public function state(Request $request, string $id): Response
    {
        $session = Sessions::session(DeskStaff::actor($request), $id);
        $response = response()->json(DeskState::staff($session));
        $response->setEtag(
            $session->workstation->public_id . '.' . $session->generation . '.' . $session->revision,
            weak: true,
        );
        $response->isNotModified($request);

        return $response;
    }

    public function draft(Request $request, string $id): JsonResponse
    {
        return response()->json(DeskState::draft(Sessions::session(DeskStaff::actor($request), $id)));
    }
}
