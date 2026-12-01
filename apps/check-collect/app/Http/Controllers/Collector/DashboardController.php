<?php

namespace App\Http\Controllers\Collector;

use App\CheckCollect\Reports\BatchPageOptions;
use App\CheckCollect\Reports\BatchPages;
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
        if ($staff->role === StaffRole::Secretary) {
            Inertia::share('batchLocations', BatchPageOptions::locations(secretary: true));

            return Inertia::render('Secretary/Index', BatchPages::listing(secretary: true));
        }

        return Inertia::render('Collector/Home', [
            'admin' => $staff->role === StaffRole::Admin,
        ]);
    }
}
