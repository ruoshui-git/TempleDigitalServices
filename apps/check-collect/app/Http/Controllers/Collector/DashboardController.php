<?php

namespace App\Http\Controllers\Collector;

use App\Enums\StaffRole;
use App\Policies\CheckCollectPolicy;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

final class DashboardController
{
    public function __invoke(Request $request): Response
    {
        $staff = CheckCollectPolicy::staff($request->user());
        CheckRequest::rememberPage($request);

        return Inertia::render($staff->role === StaffRole::Secretary ? 'Dashboard' : 'Collector/Home', [
            'admin' => $staff->role === StaffRole::Admin,
        ]);
    }
}
