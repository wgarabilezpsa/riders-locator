<?php

use Illuminate\Database\QueryException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        //
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request): bool => $request->is('api/*') || $request->expectsJson(),
        );

        $isPrototypeRequest = static fn (Request $request): bool => $request->is(
            'api/v1/prototype/*', 'api/v1/rides/*/location-beacon',
        );
        $isPrivateRideRequest = static fn (Request $request): bool => $request->routeIs('private-rides.*');

        $exceptions->report(function (QueryException $exception) use ($isPrototypeRequest, $isPrivateRideRequest): ?bool {
            if ($isPrivateRideRequest(request())) {
                Log::error('Private ride database operation failed.', ['sql_state' => $exception->getCode()]);

                return false;
            }
            if (! $isPrototypeRequest(request())) {
                return null;
            }

            Log::error('Prototype database operation failed.', ['sql_state' => $exception->getCode()]);

            return false;
        });

        $exceptions->render(function (QueryException $exception, Request $request) use ($isPrototypeRequest, $isPrivateRideRequest) {
            if ($isPrivateRideRequest($request)) {
                return response()->json(['code' => 'ride_api_unavailable'], 503, ['Cache-Control' => 'no-store']);
            }
            if ($isPrototypeRequest($request)) {
                return response()->json(['code' => 'prototype_unavailable'], 503, ['Cache-Control' => 'no-store']);
            }
        });
        $exceptions->respond(function (Response $response) use ($isPrivateRideRequest): Response {
            if ($isPrivateRideRequest(request())) {
                $response->headers->set('Cache-Control', 'no-store');
            }

            return $response;
        });
    })->create();
