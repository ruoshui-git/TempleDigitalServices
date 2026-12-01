<?php

use App\Http\Controllers\HistoryController;
use App\Http\Middleware\DeskStaff;
use App\Http\Middleware\DeskTransport;
use Illuminate\Support\Facades\Route;

Route::prefix('console/sessions')
    ->middleware([DeskTransport::class, DeskStaff::class])
    ->group(function (): void {
        Route::get('/', [HistoryController::class, 'index'])->name('desk.history.index');
        Route::get('{id}', [HistoryController::class, 'show'])->name('desk.history.show');
    });
