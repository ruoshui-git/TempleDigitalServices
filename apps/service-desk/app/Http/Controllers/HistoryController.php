<?php

namespace App\Http\Controllers;

use App\Http\Middleware\DeskStaff;
use App\ServiceDesk\DeskState;
use App\ServiceDesk\History;
use App\ServiceDesk\Sessions;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

final class HistoryController
{
    public function index(Request $request): Response
    {
        return Inertia::render('History/Index', History::sessions($request, DeskStaff::actor($request)));
    }

    public function show(Request $request, string $id): Response
    {
        $session = Sessions::session(DeskStaff::actor($request), $id);

        return Inertia::render('History/Show', [
            'state' => static fn() => DeskState::staff($session),
            'timeline' => History::timeline($request, $session),
            'documents' => static fn() => History::documents($session),
        ]);
    }
}
