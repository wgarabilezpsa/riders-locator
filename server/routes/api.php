<?php

use App\Http\Controllers\PrivateRideController;
use App\Http\Controllers\PrototypeRunController;
use App\Http\Controllers\RideLeaderController;
use App\Http\Middleware\PrivateRideApi;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->middleware('throttle:180,1')->group(function (): void {
    Route::prefix('prototype/runs/{run}')->group(function (): void {
        Route::get('snapshot', [PrototypeRunController::class, 'snapshot'])->whereUlid('run');
        Route::put('destination', [PrototypeRunController::class, 'destination'])->whereUlid('run');
        Route::post('sharing', [PrototypeRunController::class, 'startSharing'])->whereUlid('run');
        Route::delete('sharing', [PrototypeRunController::class, 'stopSharing'])->whereUlid('run');
    });
});

Route::match(['get', 'post'], 'v1/pilot-access', [PrivateRideController::class, 'pilotAccess'])
    ->middleware('throttle:pilot-access')->name('private-rides.pilot');

Route::prefix('v1')->middleware(['throttle:private-rides', PrivateRideApi::class])->name('private-rides.')->group(function (): void {
    Route::post('leader/login', [RideLeaderController::class, 'login'])->middleware('throttle:ride-login')->name('login');
    Route::post('leader/logout', [RideLeaderController::class, 'logout'])->name('logout');
    Route::post('ride-invites/redeem', [PrivateRideController::class, 'join'])->middleware('throttle:ride-join')->name('join');
    Route::get('rides', [PrivateRideController::class, 'index'])->name('index');
    Route::post('rides', [PrivateRideController::class, 'store'])->name('store');
    Route::prefix('rides/{ride}')->where(['ride' => '[0-7][0-9A-HJKMNP-TV-Za-hjkmnp-tv-z]{25}'])->group(function (): void {
        Route::post('location-beacon', [PrivateRideController::class, 'beacon'])->name('beacon');
        Route::get('snapshot', [PrivateRideController::class, 'snapshot'])->name('snapshot');
        Route::post('sharing', [PrivateRideController::class, 'startSharing'])->name('sharing.start');
        Route::delete('sharing', [PrivateRideController::class, 'stopSharing'])->name('sharing.stop');
        Route::delete('membership', [PrivateRideController::class, 'leave'])->name('leave');
        Route::put('invite', [PrivateRideController::class, 'replaceInvite'])->name('invite.replace');
        Route::delete('invite', [PrivateRideController::class, 'revokeInvite'])->name('invite.revoke');
        Route::delete('members/{member}', [PrivateRideController::class, 'remove'])->whereUlid('member')->name('remove');
        Route::put('sweep', [PrivateRideController::class, 'setSweep'])->name('sweep');
        Route::put('itinerary', [PrivateRideController::class, 'itinerary'])->name('itinerary');
        Route::put('pin', [PrivateRideController::class, 'savePin'])->name('pin.save');
        Route::delete('pin', [PrivateRideController::class, 'deletePin'])->name('pin.delete');
        Route::delete('members/{member}/pin', [PrivateRideController::class, 'removePin'])->whereUlid('member')->name('pin.remove');
        Route::put('checkpoint', [PrivateRideController::class, 'checkpoint'])->name('checkpoint');
        Route::post('start', [PrivateRideController::class, 'start'])->name('start');
        Route::post('end', [PrivateRideController::class, 'end'])->name('end');
    });
});
