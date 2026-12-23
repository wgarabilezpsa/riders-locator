<?php

use App\NativeComponents\Home;
use App\NativeComponents\PrivateRide;
use Illuminate\Support\Facades\Route;

Route::native('/', Home::class);
Route::native('/private-ride', PrivateRide::class);
