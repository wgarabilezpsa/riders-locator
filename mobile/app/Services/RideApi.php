<?php

namespace App\Services;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use LogicException;
use SensitiveParameter;

class RideApi
{
    public function origin(): ?string
    {
        $origin = trim((string) config('rides.api_origin'));
        $url = parse_url($origin);

        if (($url['scheme'] ?? '') !== 'https' || ! isset($url['host'])
            || isset($url['user']) || isset($url['pass'])
            || isset($url['query']) || isset($url['fragment'])
            || ! in_array($url['path'] ?? '', ['', '/'], true)
            || filter_var($origin, FILTER_VALIDATE_URL) === false) {
            return null;
        }

        return rtrim($origin, '/');
    }

    public function join(#[SensitiveParameter] array $attempt): Response
    {
        return $this->request()->withHeader('Idempotency-Key', $attempt['key'])->post('ride-invites/redeem', [
            'code' => $attempt['code'],
            'display_name' => $attempt['display_name'],
        ]);
    }

    public function snapshot(string $ride, #[SensitiveParameter] string $token): Response
    {
        return $this->request()->withToken($token)->get("rides/{$ride}/snapshot");
    }

    public function leave(string $ride, #[SensitiveParameter] string $token): Response
    {
        return $this->request()->withToken($token)->delete("rides/{$ride}/membership");
    }

    private function request(): PendingRequest
    {
        $origin = $this->origin() ?? throw new LogicException('Private rides require an HTTPS API origin.');

        return Http::baseUrl($origin.'/api/v1')
            ->acceptJson()
            ->withHeader('Cache-Control', 'no-store')
            ->withoutRedirecting()
            ->connectTimeout(5)
            ->timeout(8);
    }
}
