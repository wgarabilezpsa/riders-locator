<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class PrivateRideApi
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! config('rides.enabled')) {
            return response()->json(['code' => 'ride_api_disabled'], 503, ['Cache-Control' => 'no-store']);
        }

        $response = $next($request);
        $response->headers->set('Cache-Control', 'no-store');

        return $response;
    }
}
