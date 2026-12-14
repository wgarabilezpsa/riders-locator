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

    private function request(string $run, #[\SensitiveParameter] string $token): PendingRequest
    {
        if (! $this->isConfigured()) {
            throw new LogicException('The prototype requires an HTTPS API origin.');
        }

        $origin = rtrim(config('prototype.api_origin'), '/');

        return Http::baseUrl($origin.'/api/v1/prototype/runs/'.$run)
            ->withToken($token)
            ->acceptJson()
            ->withoutRedirecting()
            ->connectTimeout(2)
            ->timeout(3);
    }
}
