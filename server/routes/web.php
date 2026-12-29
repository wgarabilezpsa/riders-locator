<?php

use App\Http\Controllers\AndroidReleaseController;
use Illuminate\Support\Facades\Route;

Route::get('/', [AndroidReleaseController::class, 'show']);
Route::get('/download/android', [AndroidReleaseController::class, 'download'])
    ->middleware('throttle:10,1')->name('android.download');
