<?php

use App\Http\Controllers\MemberDraftController;
use App\Http\Controllers\MemberPageController;
use Illuminate\Support\Facades\Route;

Route::view('/', 'member.smoke')->name('member.smoke');
Route::get('/receipt', [MemberPageController::class, 'receipt'])->name('member.receipt');
Route::get('/fix', [MemberPageController::class, 'fix'])->name('member.fix');
Route::get('/receipts/{id}', [MemberPageController::class, 'receiptAlias'])->name('member.receipt-alias');
Route::get('/c/{token}', [MemberPageController::class, 'continue'])->name('member.continue');

Route::name('member.api.')->group(static function (): void {
    Route::post('/c/redeem', [MemberPageController::class, 'redeem'])->name('redeem');
    Route::post('/replacements/{id}/drafts', [MemberDraftController::class, 'replacement'])->name('replacement');
    Route::post('/{slug}/drafts', [MemberDraftController::class, 'start'])->name('start');
    Route::get('/drafts/{id}', [MemberDraftController::class, 'show'])->name('draft');
    Route::patch('/drafts/{id}', [MemberDraftController::class, 'edit'])->name('edit');
    Route::post('/drafts/{id}/images/{side}', [MemberDraftController::class, 'upload'])->name('upload');
    Route::post('/drafts/{id}/review', [MemberDraftController::class, 'review'])->name('review');
    Route::post('/drafts/{id}/submit', [MemberDraftController::class, 'submit'])->name('submit');
});

Route::get('/drafts/{id}/images/{side}', [MemberDraftController::class, 'photo'])->name('member.photo');
Route::get('/{slug}', [MemberPageController::class, 'landing'])->fallback()->name('member.landing');
