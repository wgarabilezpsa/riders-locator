<?php

namespace App\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        RateLimiter::for('private-rides', function (Request $request): array {
            $token = $request->bearerToken();

            return [
                Limit::perMinute(900)->by('ip:'.$request->ip()),
                Limit::perMinute(90)->by($token === null ? 'guest:'.$request->ip() : 'device:'.hash('sha256', $token)),
            ];
        });
        RateLimiter::for('ride-login', fn (Request $request): Limit => Limit::perMinute(8)->by($request->ip()));
        RateLimiter::for('ride-join', fn (Request $request): Limit => Limit::perMinute(30)->by($request->ip()));
    }
}
