<?php

use App\Http\Controllers\Collector\CatalogController;
use App\Http\Controllers\Collector\CheckController;
use App\Http\Controllers\Collector\CheckFileController;
use App\Http\Controllers\Collector\CheckWriteController;
use App\Http\Middleware\CollectorJson;
use Illuminate\Support\Facades\Route;

Route::prefix('collector/checks')
    ->name('collector.checks.')
    ->group(function () {
        Route::middleware(['auth', 'verified'])->group(function () {
            Route::get('/', [CheckController::class, 'index'])->name('index');
            Route::get('new', [CheckController::class, 'create'])->name('create');
            Route::get('{id}/files/{slot}', CheckFileController::class)->name('files');
        });
        Route::middleware(CollectorJson::class)->group(function () {
            Route::get('{id}', [CheckController::class, 'show'])->name('show');
            Route::post('/', [CheckWriteController::class, 'store'])->name('store');
            Route::patch('{id}/purpose', [CheckWriteController::class, 'purpose'])->name('purpose');
            Route::patch('{id}/notes', [CheckWriteController::class, 'notes'])->name('notes');
            Route::post('{id}/images/{side}', [CheckWriteController::class, 'photo'])->name('images');
            Route::post('{id}/custody', [CheckWriteController::class, 'custody'])->name('custody');
            Route::post('{id}/verification', [CheckWriteController::class, 'verification'])->name('verification');
            Route::post('{id}/transition', [CheckWriteController::class, 'transition'])->name('transition');
            Route::post('{id}/versions', [CheckWriteController::class, 'versions'])->name('versions');
            Route::post('{id}/grants', [CheckWriteController::class, 'grant'])->name('grants');
            Route::post('{id}/duplicate/dismiss', [CheckWriteController::class, 'duplicate'])->name('duplicate');
        });
    });

Route::middleware(['auth', 'verified'])
    ->prefix('admin')
    ->name('admin.')
    ->group(function () {
        Route::get('{catalog}', [CatalogController::class, 'index'])->whereIn('catalog', [
            'purposes',
            'locations',
        ])->name('catalog');
        Route::post('{catalog}', [CatalogController::class, 'save'])
            ->whereIn('catalog', ['purposes', 'locations'])
            ->name('catalog.store');
        Route::patch('{catalog}/{id}', [CatalogController::class, 'save'])
            ->whereIn('catalog', ['purposes', 'locations'])
            ->name('catalog.update');
    });
