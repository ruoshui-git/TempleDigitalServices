<?php

namespace App\Http\Controllers;

use App\CheckCollect\ContractError;
use App\CheckCollect\Reports\BatchPageOptions;
use App\CheckCollect\Reports\BatchPages;
use App\CheckCollect\Reports\BatchRequest;
use App\CheckCollect\Services\FileAccess;
use App\Enums\StaffRole;
use App\Policies\CheckCollectPolicy;
use App\Support\Tx;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

final readonly class SecretaryBatchController
{
    public function __construct(
        private FileAccess $files,
    ) {}

    public function index(Request $request): Response
    {
        $actor = CheckCollectPolicy::staff($request->user());
        if (!in_array($actor->role, [StaffRole::Secretary, StaffRole::Admin], true)) {
            ContractError::Capability->fail();
        }
        Inertia::share('batchLocations', BatchPageOptions::locations(secretary: true));

        return Inertia::render('Secretary/Index', BatchPages::listing($request->query(), secretary: true));
    }

    public function show(Request $request, string $id): Response
    {
        $id = BatchRequest::id($id);
        $actor = $request->user();
        $report = Tx::read(function () use ($actor, $id, $request): array {
            CheckCollectPolicy::batch($actor, $id, secretaryPage: true);

            return $this->files->secretary($actor, $id, BatchRequest::pageRevision($request));
        });

        return Inertia::render('Secretary/Show', $report);
    }
}
