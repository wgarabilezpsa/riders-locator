<?php

use App\NativeComponents\Home;
use App\NativeComponents\LeaderRides;
use App\NativeComponents\PilotAccess;
use App\NativeComponents\PrivateRide;
use Illuminate\Support\Facades\Route;

Route::native('/', Home::class);
Route::native('/private-ride', PrivateRide::class);
Route::native('/leader-rides', LeaderRides::class);
Route::native('/pilot-access', PilotAccess::class);
