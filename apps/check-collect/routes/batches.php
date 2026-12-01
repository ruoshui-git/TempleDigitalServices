<?php

use App\Http\Controllers\BatchController;
use App\Http\Controllers\BatchExportController;
use App\Http\Middleware\BatchPageLocation;
use Illuminate\Support\Facades\Route;

Route::prefix('collector/batches')
    ->name('collector.batches.')
    ->controller(BatchController::class)
    ->group(function () {
        Route::get('/', 'index')->middleware(BatchPageLocation::class . ':page')->name('index');
        Route::post('/', 'store')->name('store');
        Route::get('/{id}', 'show')->middleware(BatchPageLocation::class . ':page')->name('show');
        Route::patch('/{id}', 'edit')->name('edit');
        Route::post('/{id}/checks', 'add')->name('checks.add');
        Route::delete('/{id}/checks/{checkId}', 'remove')->name('checks.remove');
        Route::post('/{id}/checks/{checkId}/move', 'move')->name('checks.move');
        Route::post('/{id}/prepare', 'prepare')->name('prepare');
        Route::post('/{id}/reopen', 'reopen')->name('reopen');
        Route::post('/{id}/submit', 'submit')->name('submit');
        Route::post('/{id}/reports/{revision}/handover', 'handover')->name('handover');
    });

Route::post('/admin/batches/{id}/amendments', [BatchController::class, 'amend'])->name('admin.batches.amend');

Route::prefix('batches/{id}/reports/{revision}')
    ->middleware(BatchPageLocation::class . ':export')
    ->name('batches.reports.')
    ->controller(BatchExportController::class)
    ->group(function () {
        Route::get('/print', 'print')->name('print');
        Route::get('/pdf', 'pdf')->name('pdf');
        Route::get('/xlsx', 'xlsx')->name('xlsx');
        Route::post('/archive', 'archive')->name('archive');
        Route::get('/rows/{checkId}/files/{slot}/{sha256}', 'row')->name('row');
    });
