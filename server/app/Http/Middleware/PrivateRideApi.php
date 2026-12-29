<?php

namespace App\Http\Middleware;

use App\Services\PilotDevices;
use App\Services\RideAccess;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class PrivateRideApi
{
    public function __construct(private readonly PilotDevices $devices) {}

    public function handle(Request $request, Closure $next): Response
    {
        if ($request->routeIs('private-rides.beacon') && ! config('rides.enabled') && config('prototype.enabled')) {
            return $next($request);
        }
        if (! config('rides.enabled')) {
            RideAccess::fail('ride_api_disabled', 503);
        }
        if (! config('rides.pilot_required')) {
            return $next($request);
        }

        $hash = $this->devices->deviceHash($request);
        if (! $this->devices->allows($hash)) {
            RideAccess::fail('pilot_access_denied', 403);
        }

        $request->attributes->set('pilot_device', $hash);

        return $next($request);
    }
}
