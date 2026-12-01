<?php

use App\Http\Controllers\SecretaryBatchController;
use App\Http\Middleware\BatchPageLocation;
use Illuminate\Support\Facades\Route;

Route::get('/secretary/batches', [SecretaryBatchController::class, 'index'])->middleware(BatchPageLocation::class
. ':page')->name('secretary.batches.index');
Route::get('/secretary/batches/{id}', [SecretaryBatchController::class, 'show'])->middleware(BatchPageLocation::class
. ':page')->name('secretary.batches.show');
