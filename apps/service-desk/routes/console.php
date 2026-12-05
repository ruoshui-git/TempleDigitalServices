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

Artisan::command('tds:external-links {operation} {file}', function (): int {
    $file = (string) $this->argument('file');
    try {
        match ($this->argument('operation')) {
            'export' => \App\ServiceDesk\ExternalLinkTransfer::export($file),
            'import' => \App\ServiceDesk\ExternalLinkTransfer::import($file),
            default => throw new InvalidArgumentException(),
        };
    } catch (Throwable) {
        $this->error(__('desk.external_transfer_failed'));

        return 1;
    }

    return 0;
})->purpose(__('desk.external_transfer_description'));
