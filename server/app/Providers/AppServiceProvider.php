<?php

namespace App\Providers;

use App\Services\PilotDevices;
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
        if (! is_int(config('rides.capacity'))) {
            throw new \LogicException('RIDERS_RIDE_CAPACITY must be an integer from 2 to 255.');
        }

        foreach (['lifetime_minutes', 'leader_hours', 'enrollment_minutes', 'device_hours'] as $setting) {
            if (config('rides.'.$setting) < 1) {
                throw new \LogicException('Ride duration settings must be positive.');
            }
        }

        RateLimiter::for('private-rides', function (Request $request): array {
            if (config('rides.enabled') && config('rides.pilot_required')) {
                $key = $request->header('X-Riders-Pilot-Key', '');
                if (! preg_match('/\A[a-f0-9]{64}\z/', $key)
                    || ! app(PilotDevices::class)->allows($hash = hash('sha256', $key))) {
                    return [Limit::perMinute(90)->by('denied:'.$request->ip())];
                }

                // Only enrolled devices share the higher carrier NAT allowance.
                $request->attributes->set('pilot_device', $hash);

                return [
                    Limit::perMinute(90)->by('enrolled:'.$hash),
                    Limit::perMinute(24000)->by('carrier:'.$request->ip()),
                ];
            }

            $device = $request->bearerToken();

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
