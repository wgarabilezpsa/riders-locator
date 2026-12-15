<?php

namespace App\Services;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use LogicException;

class PrototypeApi
{
    public function isConfigured(): bool
    {
        $origin = parse_url((string) config('prototype.api_origin'));

        return ($origin['scheme'] ?? '') === 'https'
            && isset($origin['host'])
            && ! isset($origin['user'])
            && ! isset($origin['pass'])
            && ! isset($origin['fragment'])
            && ! isset($origin['query'])
            && in_array($origin['path'] ?? '', ['', '/'], true);
    }

    public function snapshot(string $run, #[\SensitiveParameter] string $token): Response
    {
        return $this->request($run, $token)->get('snapshot');
    }

    public function setDestination(string $run, #[\SensitiveParameter] string $token, array $destination): Response
    {
        return $this->request($run, $token)->put('destination', $destination);
    }

    public function startSharing(string $run, #[\SensitiveParameter] string $token): Response
    {
        return $this->request($run, $token)->post('sharing');
    }

    public function stopSharing(string $run, #[\SensitiveParameter] string $token, string $generation): Response
    {
        return $this->request($run, $token)->withQueryParameters(['generation' => $generation])->delete('sharing');
    }

    public function uploadUrl(string $run, mixed $endpoint): ?string
    {
        $path = '/api/v1/rides/'.strtolower($run).'/location-beacon';

        return $endpoint === $path && $this->isConfigured() ? $this->origin().$path : null;
    }

    public function revokeUrl(string $run, string $generation): string
    {
        return $this->runUrl($run).'/sharing?'.http_build_query(['generation' => $generation]);
    }

    private function origin(): string
    {
        return rtrim(config('prototype.api_origin'), '/');
    }

    private function runUrl(string $run): string
    {
        return $this->origin().'/api/v1/prototype/runs/'.$run;
    }

    private function request(string $run, #[\SensitiveParameter] string $token): PendingRequest
    {
        if (! $this->isConfigured()) {
            throw new LogicException('The prototype requires an HTTPS API origin.');
        }

        return Http::baseUrl($this->runUrl($run))
            ->withToken($token)
            ->acceptJson()
            ->withoutRedirecting()
            ->connectTimeout(2)
            ->timeout(3);
    }
}
