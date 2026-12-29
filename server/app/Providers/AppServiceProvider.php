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
        foreach (['lifetime_minutes', 'leader_hours', 'enrollment_minutes', 'device_hours'] as $setting) {
            if (config('rides.'.$setting) < 1) {
                throw new \LogicException('Ride duration settings must be positive.');
            }
        }

        RateLimiter::for('private-rides', function (Request $request): array {
            $token = $request->bearerToken();
            $key = $request->header('X-Riders-Pilot-Key');
            $device = is_string($key) && preg_match('/\A[a-f0-9]{64}\z/', $key) ? $key : $token;

            return [
                Limit::perMinute(900)->by('ip:'.$request->ip()),
                Limit::perMinute(90)->by($device === null ? 'guest:'.$request->ip() : 'device:'.hash('sha256', $device)),
            ];
        });
        RateLimiter::for('pilot-access', fn (Request $request): Limit => Limit::perMinute(30)->by($request->ip()));
        RateLimiter::for('ride-login', function (Request $request): array {
            $email = $request->input('email');
            $account = is_string($email) ? strtolower($email) : '';

            return [
                Limit::perMinute(8)->by('ip:'.$request->ip()),
                Limit::perMinute(8)->by('account:'.hash('sha256', $account)),
            ];
        });
        RateLimiter::for('ride-join', fn (Request $request): array => [
            Limit::perMinute(30)->by('ip:'.$request->ip()),
            Limit::perMinute(8)->by('device:'.($request->attributes->get('pilot_device') ?? $request->ip())),
        ]);
    }
}
