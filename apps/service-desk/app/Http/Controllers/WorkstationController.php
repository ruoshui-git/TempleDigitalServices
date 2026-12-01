<?php

namespace App\Http\Controllers;

use App\Http\Middleware\DeskStaff;
use App\Models\ManualAsset;
use App\Models\User;
use App\Models\Workstation;
use App\ServiceDesk\DeskAudit;
use App\ServiceDesk\DeskInput;
use App\ServiceDesk\DeskJson;
use App\ServiceDesk\DeskState;
use App\ServiceDesk\Devices;
use App\ServiceDesk\Presentations;
use App\ServiceDesk\SessionInput;
use App\ServiceDesk\Sessions;
use App\Support\Tx;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;
use Symfony\Component\HttpFoundation\Response;

final class WorkstationController
{
    public function show(Request $request): InertiaResponse
    {
        $workstations = self::stations(DeskStaff::actor($request));
        $parameters = $request->query();
        if (array_diff_key($parameters, ['workstation' => true]) !== []) {
            DeskInput::invalid('workstation');
        }
        $selected = array_key_exists('workstation', $parameters)
            ? Sessions::station(DeskInput::id($parameters['workstation'], 'workstation'))->public_id
            : $workstations[0]['public_id'] ?? null;

        // The locale form redirects back without a Referer, including after an Inertia visit.
        $request->session()->setPreviousUrl($request->fullUrl());

        return Inertia::render('Console', [
            'workstations' => $workstations,
            'selected_workstation_id' => $selected,
            'manual_assets' => ManualAsset::query()
                ->orderBy('public_id')
                ->get()
                ->map(Presentations::manualAsset(...))
                ->all(),
        ]);
    }

    public function index(Request $request): JsonResponse
    {
        return response()->json(self::stations(DeskStaff::actor($request)));
    }

    public function create(Request $request): JsonResponse
    {
        $actor = DeskStaff::admin($request);
        $input = DeskInput::object(DeskJson::read($request), ['name']);
        $name = DeskInput::text($input->name, 'name', 120);
        $result = Tx::write(static function () use ($actor, $name): array {
            $station = new Workstation();
            $station->name = $name;
            $station->generation_changed_at = DeskState::now();
            $station->save();
            $station->refresh();
            DeskAudit::workstation($actor, $station, 'workstation.created');

            return DeskState::workstation($station, $actor);
        });

        return response()->json($result, 201);
    }

    public function issue(Request $request, string $id): JsonResponse
    {
        $actor = DeskStaff::admin($request);
        if ($request->getContent() !== '') {
            DeskInput::invalid('body');
        }
        $pairing = Tx::write(static function () use ($actor, $id): array {
            $station = Sessions::station($id);
            $pairing = Devices::issue($station);
            DeskAudit::workstation($actor, $station, 'workstation.pairing_issued');

            return $pairing;
        });

        return response()->json($pairing, 201);
    }

    public function revoke(Request $request, string $id): Response
    {
        $actor = DeskStaff::admin($request);
        if ($request->getContent() !== '') {
            DeskInput::invalid('body');
        }
        Tx::write(static function () use ($actor, $id): void {
            $station = Sessions::station($id);
            Devices::revoke($station);
            DeskAudit::workstation($actor, $station, 'workstation.pairing_revoked');
        });

        return response()->noContent();
    }

    public function start(Request $request, string $id): JsonResponse
    {
        $input = DeskInput::object(DeskJson::read($request), ['expected_generation']);

        return response()->json(
            Sessions::start(DeskStaff::actor($request), $id, SessionInput::generation($input)),
            201,
        );
    }

    public function takeover(Request $request, string $id): JsonResponse
    {
        $actor = DeskStaff::admin($request);
        $input = DeskInput::object(DeskJson::read($request), ['expected_generation', 'expected_revision', 'reason']);

        return response()->json(
            Sessions::takeover(
                $actor,
                $id,
                SessionInput::generation($input),
                SessionInput::revision($input),
                DeskInput::text($input->reason, 'reason', 500),
            ),
            201,
        );
    }

    public function reset(Request $request, string $id): JsonResponse
    {
        $input = DeskInput::object(DeskJson::read($request), ['expected_generation', 'expected_revision', 'reason']);

        return response()->json(Sessions::reset(
            DeskStaff::actor($request),
            $id,
            SessionInput::generation($input),
            $input->expected_revision === null ? null : SessionInput::revision($input),
            SessionInput::reason($input),
        ));
    }

    /** @return list<array<string, mixed>> */
    private static function stations(User $actor): array
    {
        return Workstation::query()
            ->with('activeSession')
            ->orderBy('public_id')
            ->get()
            ->map(static fn(Workstation $station): array => DeskState::workstation($station, $actor))
            ->values()
            ->all();
    }
}
