<?php

namespace App\Services;

use SensitiveParameter;

class RideDevice
{
    public function read(): ?array
    {
        $result = $this->call('ReadRide');

        if (($result['status'] ?? null) === 'empty') {
            return [];
        }

        $record = is_string($result['value'] ?? null) ? json_decode($result['value'], true) : null;

        return is_array($record) ? $record : null;
    }

    public function write(#[SensitiveParameter] array $record): bool
    {
        $value = json_encode($record);

        return $value !== false && ($this->call('WriteRide', ['value' => $value])['success'] ?? false) === true;
    }

    public function elapsedMilliseconds(): int
    {
        $milliseconds = $this->call('ElapsedTime')['milliseconds'] ?? null;

        return is_int($milliseconds) ? $milliseconds : (int) (hrtime(true) / 1_000_000);
    }

    private function call(string $method, #[SensitiveParameter] array $parameters = []): array
    {
        if (! function_exists('nativephp_call')) {
            return [];
        }

        $result = json_decode(nativephp_call('RidersLocation.'.$method, json_encode($parameters)) ?? '', true);

        return is_array($result) ? $result : [];
    }
}
