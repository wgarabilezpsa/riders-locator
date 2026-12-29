<?php

namespace App\Concerns;

use App\Services\PrototypeLocation;
use App\Services\RideApi;
use App\Services\RideDevice;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Str;

trait SharesRideLocation
{
    private array $sharing = [];

    private string $sharingMessage = '';

    private ?string $stoppedGeneration = null;

    private bool $needsEnrollment = false;

    private function enrollmentDenied(Response $response): bool
    {
        if ($response->status() !== 403 || $response->json('code') !== 'pilot_access_denied') {
            return false;
        }

        // Retain the membership and any queued stop for recovery on the same origin.
        $this->needsEnrollment = true;
        if (isset($this->sharing['generation'])) {
            app(PrototypeLocation::class)->stop($this->sharing['generation']);
            $this->sharing['stop'] = true;
            app(RideDevice::class)->write($this->sharing, 'sharing');
        }
        $this->clearPlaces();
        $this->snapshot = null;
        $this->message = 'Device access ended. Reconnect in Wireless setup, then retry.';

        return true;
    }

    private function restoreSharing(string $ride): void
    {
        $record = app(RideDevice::class)->read('sharing');
        if (($record['origin'] ?? null) === $this->origin && ($record['ride_id'] ?? null) === $ride
            && ($record['account'] ?? null) === hash('sha256', $this->rideToken())) {
            $this->sharing = $record;
            if (isset($record['generation']) && (isset($record['stop']) || ! in_array(app(PrototypeLocation::class)->state($record['generation']), ['starting', 'active'], true))) {
                $this->stopSharing();
            }
        }
    }

    public function startSharing(): void
    {
        $snapshot = $this->snapshot;
        if ($snapshot?->status !== 'active' || isset($this->sharing['generation']) || $snapshot->serverTime + $this->elapsed() - $this->syncedAt >= $snapshot->expiresAt) {
            return;
        }

        $location = app(PrototypeLocation::class);
        $permission = $location->prepare();
        if ($permission !== 'ready') {
            $this->sharingMessage = match ($permission) {
                'permission_required' => 'Allow precise location, then tap Start sharing again.',
                'notification_requested' => 'Allow notifications to stop sharing from the lock screen. Tap Start sharing again.',
                'gps_disabled' => 'Turn on device location, then tap Start sharing again.',
                default => 'GPS sharing is unavailable on this device.',
            };

            return;
        }

        $device = app(RideDevice::class);
        $record = [
            'origin' => $this->origin, 'ride_id' => $snapshot->id,
            'account' => hash('sha256', $this->rideToken()), 'key' => $this->sharing['key'] ?? Str::random(48),
        ];
        if (! $device->write($record, 'sharing')) {
            $this->sharingMessage = 'Unlock your device and retry secure storage.';

            return;
        }
        $this->sharing = $record;
        $api = app(RideApi::class);
        $sentAt = $this->elapsed();
        try {
            $response = $api->startSharing($snapshot->id, $this->rideToken(), $record['key']);
        } catch (ConnectionException) {
            $this->sharingMessage = 'Could not confirm sharing. Tap Start sharing to retry.';

            return;
        }
        if ($this->enrollmentDenied($response)) {
            return;
        }
        if (! $response->successful()) {
            if ($response->status() === 409) {
                $this->forgetSharing();
            }
            $this->sharingMessage = 'Could not start sharing. Refresh the ride and try again.';

            return;
        }

        $generation = $response->json('generation');
        if (! is_string($generation) || ! Str::isUlid($generation)) {
            $this->sharingMessage = 'Could not verify the sharing session. Refresh the ride.';

            return;
        }

        $this->sharing = $record + ['generation' => $generation];
        $upload = $response->json('upload_token');
        $expiry = $response->json('expires_at');
        $serverTime = $response->json('server_time');
        $path = "/api/v1/rides/{$snapshot->id}";
        $duration = is_int($expiry) && is_int($serverTime) ? $expiry - $serverTime - ($this->elapsed() - $sentAt) : 0;
        if (! $device->write($this->sharing, 'sharing')
            || $response->json('upload_endpoint') !== $path.'/location-beacon'
            || ! is_string($upload) || ! preg_match('/\A[a-f0-9]{64}\z/', $upload)
            || $duration <= 0 || $duration > 43_200_000 || $expiry > $snapshot->expiresAt
            || ! $location->start([
                'generation' => $generation,
                'uploadUrl' => $this->origin.$path.'/location-beacon',
                'uploadToken' => $upload,
                'revokeUrl' => $this->origin.$path.'/sharing?generation='.$generation,
                'revokeToken' => $this->rideToken(),
                'pilotKey' => $api->pilotKey($this->origin),
                'serverTimeMs' => $serverTime + ($this->elapsed() - $sentAt),
                'durationMs' => $duration,
            ])) {
            $this->stopSharing();
            if ($this->sharing === []) {
                $this->sharingMessage = 'Could not start the Android GPS sender. Try again.';
            }

            return;
        }

        $this->sharingMessage = '';
        $this->stoppedGeneration = null;
    }

    public function stopSharing(): void
    {
        $generation = $this->sharing['generation'] ?? $this->snapshot?->generation;
        if ($generation === null) {
            return;
        }
        $this->sharing += [
            'origin' => $this->origin, 'ride_id' => $this->snapshot?->id,
            'account' => hash('sha256', $this->rideToken()), 'generation' => $generation,
        ];
        $this->sharing['stop'] = true;
        app(RideDevice::class)->write($this->sharing, 'sharing');
        app(PrototypeLocation::class)->stop($generation);
        $this->stoppedGeneration = $generation;
        $this->sharingMessage = 'GPS stopped on this device. Your last location may remain visible for up to five minutes while the stop is pending.';
        $this->confirmStop();
    }

    private function confirmStop(): void
    {
        try {
            $response = app(RideApi::class)->stopSharing($this->sharing['ride_id'], $this->rideToken(), $this->sharing['generation']);
        } catch (ConnectionException) {
            return;
        }
        if ($this->enrollmentDenied($response)) {
            return;
        }
        if ($response->noContent() || in_array($response->json('code'), ['ride_closed', 'membership_revoked', 'ride_not_found'], true)) {
            $this->forgetSharing();
            $this->sharingMessage = 'Location sharing stopped.';
        }
    }

    private function syncSharing(): void
    {
        if ($this->stoppedGeneration !== null && $this->snapshot->generation !== $this->stoppedGeneration) {
            $this->stoppedGeneration = null;
            if ($this->snapshot->generation !== null) {
                $this->sharingMessage = '';
            }
        }
        $generation = $this->sharing['generation'] ?? null;
        if ($generation === null) {
            if (isset($this->sharing['key']) && $this->sharingMessage === '') {
                $this->sharingMessage = 'Tap Start sharing to retry the interrupted request.';
            }

            return;
        }
        $location = app(PrototypeLocation::class);
        if ($this->snapshot->generation !== $generation) {
            $location->stop($generation);
            $this->forgetSharing();
            $this->sharingMessage = $this->snapshot->generation === null ? 'Location sharing stopped.' : '';

            return;
        }
        if (isset($this->sharing['stop']) || ! in_array($location->state($generation), ['starting', 'active'], true)) {
            $this->stopSharing();
        }
    }

    private function forgetSharing(): void
    {
        if ($this->sharing !== []) {
            app(RideDevice::class)->write([], 'sharing');
        }
        $this->sharing = [];
    }

    private function clearSharing(): void
    {
        if (isset($this->sharing['generation'])) {
            app(PrototypeLocation::class)->stop($this->sharing['generation']);
        }
        $this->forgetSharing();
        $this->sharingMessage = '';
        $this->stoppedGeneration = null;
    }

    private function hideOwnLocation(): bool
    {
        return $this->stoppedGeneration !== null && $this->snapshot?->generation === $this->stoppedGeneration;
    }

    private function sharingControls(): array
    {
        $startPending = isset($this->sharing['key']) && ! isset($this->sharing['generation']);
        $sharingActive = isset($this->sharing['generation']) || (! $this->hideOwnLocation() && $this->snapshot?->generation !== null);
        $stopPending = isset($this->sharing['stop']);

        return [
            'sharingStatus' => match (true) {
                $stopPending => 'Stop pending',
                $startPending => 'Start pending',
                $sharingActive => 'GPS sharing on',
                default => 'GPS sharing off',
            },
            'canStartSharing' => ! $sharingActive || $startPending,
            'canStopSharing' => $sharingActive,
            'sharingPending' => $stopPending,
            'sharingMessage' => $this->sharingMessage,
        ];
    }
}
