<?php

use Illuminate\Support\Facades\Route;

Route::get('/', static fn() => response()->json(['status' => 'ok']))->name('member.smoke');
