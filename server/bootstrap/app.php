<?php

use App\Http\Middleware\SecureRequests;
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
        $middleware->trustProxies(headers: Request::HEADER_X_FORWARDED_FOR | Request::HEADER_X_FORWARDED_PROTO);
        $middleware->append(SecureRequests::class);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request): bool => $request->is('api/*') || $request->expectsJson(),
        );

        $exceptions->report(function (Throwable $exception): ?bool {
            if (! request()->is('api/*')) {
                return null;
            }

            Log::error('API request failed.', ['exception_type' => $exception::class]);

            return false;
        });

        $exceptions->render(function (QueryException $exception, Request $request) {
            if ($request->is('api/*')) {
                $code = $request->is('api/v1/prototype/*') ? 'prototype_unavailable' : 'ride_api_unavailable';

                return response()->json(['code' => $code], 503);
            }
        });

        $exceptions->respond(fn (Response $response) => SecureRequests::headers(request(), $response));
    })->create();
