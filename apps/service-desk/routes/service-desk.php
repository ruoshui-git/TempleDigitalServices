<?php

use App\Http\Controllers\DeskSessionController;
use App\Http\Controllers\DeviceSetupController;
use App\Http\Controllers\KioskController;
use App\Http\Controllers\WorkstationController;
use App\Http\Middleware\DeskStaff;
use App\Http\Middleware\DeskTransport;
use App\Http\Middleware\KioskDevice;
use Illuminate\Support\Facades\Route;

Route::middleware(DeskTransport::class)->group(function (): void {
    Route::get('console', [WorkstationController::class, 'show'])->middleware(['auth', 'verified'])->name(
        'desk.console',
    );
    Route::get('console/devices', DeviceSetupController::class)->middleware([
        'auth',
        'verified',
        DeskStaff::class,
    ])->name('desk.devices');

    Route::get('console/sessions/{id}/assets/{slot}', [DeskSessionController::class, 'asset'])->name(
        'desk.api.sessions.asset',
    );

    Route::prefix('console')
        ->name('desk.api.')
        ->middleware(DeskStaff::class)
        ->group(function (): void {
            Route::get('workstations', [WorkstationController::class, 'index'])->name('workstations');
            Route::post('workstations', [WorkstationController::class, 'create'])->name('workstations.create');
            Route::post('workstations/{id}/pairings', [WorkstationController::class, 'issue'])->name('pairings.issue');
            Route::delete('workstations/{id}/pairing', [WorkstationController::class, 'revoke'])->name(
                'pairings.revoke',
            );
            Route::post('workstations/{id}/sessions', [WorkstationController::class, 'start'])->name('sessions.start');
            Route::post('workstations/{id}/takeover', [WorkstationController::class, 'takeover'])->name(
                'sessions.takeover',
            );
            Route::post('workstations/{id}/reset', [WorkstationController::class, 'reset'])->name('workstations.reset');
            Route::get('sessions/{id}/state', [DeskSessionController::class, 'state'])->name('sessions.state');
            Route::get('sessions/{id}/draft', [DeskSessionController::class, 'draft'])->name('sessions.draft');
            Route::post('sessions/{id}/screen', [DeskSessionController::class, 'present'])->name('sessions.screen');
            Route::post('sessions/{id}/end', [DeskSessionController::class, 'end'])->name('sessions.end');
        });

    Route::get('kiosk', [KioskController::class, 'shell'])->name('desk.kiosk');
    Route::post('kiosk/pair', [KioskController::class, 'pair'])->name('desk.api.kiosk.pair');
    Route::prefix('kiosk')
        ->name('desk.api.kiosk.')
        ->middleware(KioskDevice::class)
        ->group(function (): void {
            Route::get('state', [KioskController::class, 'state'])->name('state');
            Route::put('screens/{screen_id}/draft', [KioskController::class, 'draft'])->name('draft');
            Route::post('screens/{screen_id}/response', [KioskController::class, 'respond'])->name('response');
            Route::get('documents/{id}/files/{slot}', [KioskController::class, 'file'])->name('file');
        });
});
