<?php

namespace App\Services;

use Native\Mobile\Facades\System;

class PrototypeLocation
{
    public function available(): bool
    {
        return function_exists('nativephp_call') && System::isAndroid();
    }

    public function prepare(): string
    {
        return $this->call('Prepare')['state'] ?? 'unavailable';
    }

    public function start(#[\SensitiveParameter] array $session): bool
    {
        return ($this->call('Start', $session)['success'] ?? false) === true;
    }

    public function stop(string $generation): void
    {
        $this->call('Stop', ['generation' => $generation]);
    }

    public function state(string $generation): string
    {
        return $this->call('Status', ['generation' => $generation])['state'] ?? 'idle';
    }

    private function call(string $method, #[\SensitiveParameter] array $parameters = []): array
    {
        if (! $this->available()) {
            return [];
        }

        $result = nativephp_call('RidersLocation.'.$method, json_encode($parameters)) ?? '';
        $decoded = json_decode($result, true);

        return is_array($decoded) ? $decoded : [];
    }
}
