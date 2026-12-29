<?php

namespace App\Http\Middleware;

use App\Services\RideAccess;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class SecureRequests
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! app()->environment('local', 'testing')) {
            $url = parse_url(config('app.url'));
            if (($url['scheme'] ?? '') !== 'https' || ! $request->isSecure()
                || $request->getHost() !== strtolower($url['host'] ?? '')
                || $request->getPort() !== ($url['port'] ?? 443)) {
                abort(400, 'Use the configured HTTPS address.');
            }
        }

        if ($request->is('api/*')) {
            $this->validateRequest($request);
        }

        return self::headers($request, $next($request));
    }

    private function validateRequest(Request $request): void
    {
        $authorization = $request->header('Authorization');
        if ($authorization !== null && ! preg_match('/\ABearer [A-Za-z0-9_|-]{1,160}\z/i', $authorization)) {
            RideAccess::fail('invalid_credential', 401);
        }
        if ($request->headers->has('X-HTTP-Method-Override') || $request->has('_method')
            || ($request->query->count() && ! ($request->isMethod('DELETE')
                && $request->is('api/v1/*/sharing') && $request->query->keys() === ['generation']))) {
            RideAccess::fail('invalid_request', 400);
        }

        $body = $request->getContent();
        if (strlen($body) > 16_384) {
            RideAccess::fail('request_too_large', 413);
        }
        if ($body === '' && ! $request->request->count() && ! $request->files->count()) {
            return;
        }
        if (! $request->isJson() || $request->files->count()) {
            RideAccess::fail('json_required', 415);
        }
        if ($body !== '[]' && ! is_object(json_decode($body, false, 16))) {
            RideAccess::fail('invalid_json', 400);
        }
    }

    public static function headers(Request $request, Response $response): Response
    {
        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->headers->set('Referrer-Policy', 'no-referrer');
        $response->headers->set('X-Frame-Options', 'DENY');
        $response->headers->set('Content-Security-Policy', "default-src 'none'; style-src 'self'; base-uri 'none'; frame-ancestors 'none'; form-action 'none'");
        if ($request->isSecure() && ! app()->environment('local', 'testing')) {
            $response->headers->set('Strict-Transport-Security', 'max-age=31536000');
        }
        if ($request->is('api/*')) {
            $response->headers->set('Cache-Control', 'no-store');
        }

        return $response;
    }
}
