<?php

namespace App\Services;

use Native\Mobile\Facades\System;

class PrototypeGuidance
{
    public function available(): bool
    {
        return $this->call('GuidanceAvailable');
    }

    public function open(array $destination, int $remainingMs): bool
    {
        return $this->call('OpenGuidance', [
            'label' => $destination['label'] ?? null,
            'latitude' => $destination['latitude'] ?? null,
            'longitude' => $destination['longitude'] ?? null,
            'remainingMs' => $remainingMs,
        ]);
    }

    public function openRide(RideSnapshot $snapshot, array $destination, int $remainingMs, string $origin, #[\SensitiveParameter] string $token): bool
    {
        $api = app(RideApi::class);

        return $this->call('OpenGuidance', [
            'label' => $destination['label'],
            'latitude' => (float) $destination['latitude'],
            'longitude' => (float) $destination['longitude'],
            'remainingMs' => $remainingMs,
            'mode' => $snapshot->mode,
            'rideId' => $snapshot->id,
            'origin' => $origin,
            'token' => $token,
            'pilotKey' => $api->pilotKey($origin),
            'checkpointRevision' => $snapshot->checkpoint['revision'] ?? 0,
            'generation' => $snapshot->generation,
        ]);
    }

    public function watching(string $ride): bool
    {
        return $this->call('GuidanceWatching', ['rideId' => $ride]);
    }

    private function call(string $function, #[\SensitiveParameter] array $parameters = []): bool
    {
        if (! function_exists('nativephp_call') || ! System::isAndroid()) {
            return false;
        }

        $result = nativephp_call('RidersLocation.'.$function, json_encode($parameters + [
            'provider' => config('prototype.guidance_provider'),
            'mode' => config('prototype.guidance_mode'),
            'routeUrl' => config('prototype.valhalla_url'),
        ]));

        return (json_decode($result ?? '', true)['success'] ?? false) === true;
    }
}
