<?php

use App\Http\Controllers\PrototypeRunController;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->middleware('throttle:180,1')->group(function (): void {
    Route::prefix('prototype/runs/{run}')->group(function (): void {
        Route::get('snapshot', [PrototypeRunController::class, 'snapshot'])->whereUlid('run');
        Route::put('destination', [PrototypeRunController::class, 'destination'])->whereUlid('run');
        Route::post('sharing', [PrototypeRunController::class, 'startSharing'])->whereUlid('run');
        Route::delete('sharing', [PrototypeRunController::class, 'stopSharing'])->whereUlid('run');
    });

    Route::post('rides/{run}/location-beacon', [PrototypeRunController::class, 'beacon'])
        ->whereUlid('run')->name('prototype.beacon');
});
