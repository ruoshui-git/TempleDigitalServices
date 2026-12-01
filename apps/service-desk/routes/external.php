<?php

use App\Http\Controllers\ExternalSettingsController;
use App\Http\Controllers\ExternalWorkflowController;
use App\Http\Middleware\DeskStaff;
use App\Http\Middleware\DeskTransport;
use App\Http\Middleware\KioskDevice;
use Illuminate\Support\Facades\Route;

Route::middleware(DeskTransport::class)->group(function (): void {
    Route::prefix('console')
        ->middleware(DeskStaff::class)
        ->group(function (): void {
            Route::get('external-apps', [ExternalSettingsController::class, 'index'])->name('desk.external.index');
            Route::post('external-apps', [ExternalSettingsController::class, 'create'])->name('desk.external.create');
            Route::patch('external-apps/{key}', [ExternalSettingsController::class, 'edit'])->name(
                'desk.external.edit',
            );
            Route::post('sessions/{id}/external-completion', [ExternalWorkflowController::class, 'complete'])->name(
                'desk.api.sessions.external-completion',
            );
        });

    Route::prefix('kiosk/screens/{screen_id}')
        ->name('desk.api.kiosk.')
        ->middleware(KioskDevice::class)
        ->group(function (): void {
            Route::post('external-launch', [ExternalWorkflowController::class, 'launch'])->name('external-launch');
            Route::post('external-return-request', [ExternalWorkflowController::class, 'requestReturn'])->name(
                'external-return-request',
            );
        });
});
