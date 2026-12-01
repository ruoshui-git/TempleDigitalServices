<?php

use Illuminate\Support\Facades\Route;

Route::inertia('/', 'Welcome')->name('home');

Route::middleware(['auth', 'verified'])->group(function () {
    Route::inertia('dashboard', 'Dashboard')->middleware('can:dashboard')->name('dashboard');
    Route::get('admin/diagnostics', \App\Http\Controllers\DiagnosticsController::class)->middleware(
        'can:diagnostics',
    )->name('admin.diagnostics');
});

require __DIR__ . '/settings.php';
