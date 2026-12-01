<?php

use App\Http\Controllers\GuidedRegistrationController;
use App\Http\Middleware\DeskStaff;
use App\Http\Middleware\DeskTransport;
use Illuminate\Support\Facades\Route;

Route::prefix('console')
    ->name('desk.api.guided.')
    ->middleware([DeskTransport::class, DeskStaff::class])
    ->group(function (): void {
        Route::post('sessions/{id}/registrations', [GuidedRegistrationController::class, 'start'])->name('start');
        Route::post('registrations/{id}/transition', [GuidedRegistrationController::class, 'transition'])->name(
            'transition',
        );
        Route::post('registrations/{id}/resume', [GuidedRegistrationController::class, 'resume'])->name('resume');
        Route::post('registrations/{id}/documents', [GuidedRegistrationController::class, 'prepare'])->name('prepare');
        Route::get('registrations/{id}/documents', [GuidedRegistrationController::class, 'documents'])->name(
            'documents',
        );
        Route::get('documents/{id}/files/{slot}', [GuidedRegistrationController::class, 'file'])->name('file');
    });
