<?php

use App\ServiceDesk\AgreementArtifactPurge;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Artisan::command('tds:purge-agreement-artifacts', function (): int {
    try {
        $deleted = AgreementArtifactPurge::run();
    } catch (Throwable) {
        $this->error(__('guided.artifact_purge.failed'));

        return 1;
    }

    $this->info(__('guided.artifact_purge.removed', ['count' => $deleted]));

    return 0;
})->purpose(__('guided.artifact_purge.description'));
