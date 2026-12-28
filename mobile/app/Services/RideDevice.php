<?php

namespace App\Services;

use SensitiveParameter;

class RideDevice
{
    public function read(string $slot = 'member'): ?array
    {
        $result = $this->call('ReadRide', ['slot' => $slot]);

        if (($result['status'] ?? null) === 'empty') {
            return [];
        }

        $record = is_string($result['value'] ?? null) ? json_decode($result['value'], true) : null;

        return is_array($record) ? $record : null;
    }

    public function write(#[SensitiveParameter] array $record, string $slot = 'member'): bool
    {
        $value = json_encode($record);

        return $value !== false && ($this->call('WriteRide', ['value' => $value, 'slot' => $slot])['success'] ?? false) === true;
    }

    public function copyInvite(#[SensitiveParameter] string $code): bool
    {
        return ($this->call('CopyInvite', ['code' => $code])['success'] ?? false) === true;
    }

    public function searchPlaces(string $id, string $query): ?array
    {
        $result = $this->call('SearchPlaces', ['id' => $id, 'query' => $query]);
        if (($result['pending'] ?? false) === true) {
            return null;
        }

        $places = json_decode($result['results'] ?? '[]', true);

        return is_array($places) ? $places : [];
    }

    public function mapCenter(string $id): array
    {
        return $this->call('MapCenter', ['id' => $id]);
    }

    public function pinLocation(string $id): array
    {
        return $this->call('PinLocation', ['id' => $id]);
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
