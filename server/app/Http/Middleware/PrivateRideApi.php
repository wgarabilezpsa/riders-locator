<?php

namespace App\Http\Middleware;

use App\Services\RideAccess;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class PrivateRideApi
{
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

        // The private-rides limiter verifies enrollment before assigning its buckets.
        if (! $request->attributes->has('pilot_device')) {
            RideAccess::fail('pilot_access_denied', 403);
        }

        return $next($request);
    }
}
