<?php

use App\Http\Controllers\AuditController;
use App\Http\Controllers\LocaleController;
use Illuminate\Support\Facades\Route;

Route::post('locale', LocaleController::class)->name('locale.update');

Route::inertia('/', 'Welcome')->name('home');

Route::middleware(['auth', 'verified'])->group(function () {
    Route::get('dashboard', \App\Http\Controllers\Collector\DashboardController::class)->middleware(
        'can:dashboard',
    )->name('dashboard');
    Route::get('admin/audit', AuditController::class)->middleware('can:audit')->name('admin.audit');
    Route::get('admin/diagnostics', \App\Http\Controllers\DiagnosticsController::class)->middleware(
        'can:diagnostics',
    )->name('admin.diagnostics');
});

require __DIR__ . '/settings.php';

require __DIR__ . '/collector.php';

require __DIR__ . '/batches.php';

require __DIR__ . '/secretary.php';
