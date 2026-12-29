<?php

namespace App\Concerns;

use App\Services\PrototypeGuidance;
use App\Services\RideApi;
use App\Services\RideDevice;
use App\Services\RideSnapshot;
use Closure;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Str;

trait RidePlaces
{
    public string $pinLabel = '';

    private ?array $pinDraft = null;

    private ?string $fixRequest = null;

    private ?string $mapFocus = null;

    private int $focusVersion = 0;

    private string $placeMessage = '';

    public function editPin(): void
    {
        if ($this->snapshot?->status !== 'active') {
            return;
        }
        $own = $this->snapshot->ownPin();
        $this->pinLabel = $own['label'] ?? '';
        $this->pinDraft = $own ?? [];
        $this->fixRequest = null;
        $this->placeMessage = '';
    }

    public function pickPin(): void
    {
        if ($this->pinDraft === null) {
            return;
        }
        $point = $this->pinDraft ?: $this->snapshot->checkpoint;
        $this->pinDraft = [
            'id' => Str::random(24), 'kind' => $point === null ? 'world' : 'picker',
            'latitude' => $point['latitude'] ?? 0, 'longitude' => $point['longitude'] ?? 0,
        ];
        $this->fixRequest = null;
        $this->placeMessage = 'Move the map until the crosshair is over the place.';
    }

    public function usePinLocation(): void
    {
        if ($this->pinDraft === null) {
            return;
        }
        $this->fixRequest = Str::random(24);
        $this->pollPinLocation();
    }

    private function pollPinLocation(): void
    {
        if ($this->fixRequest === null) {
            return;
        }
        $result = app(RideDevice::class)->pinLocation($this->fixRequest);
        if (($result['state'] ?? null) === 'pending') {
            $this->placeMessage = 'Finding your current location…';

            return;
        }
        $this->fixRequest = null;
        if (! RideSnapshot::hasCoordinates($result)) {
            $this->placeMessage = ($result['state'] ?? null) === 'permission_required'
                ? 'Allow precise location and tap Use my location again.'
                : 'Could not get a fresh location. Try again or choose on the map.';

            return;
        }
        $this->pinDraft = $result;
        $this->placeMessage = 'Location captured. This pin stays here as you move.';
    }

    public function savePin(): void
    {
        if ($this->pinDraft === null || $this->fixRequest !== null) {
            return;
        }
        $label = trim($this->pinLabel);
        if ($label === '' || mb_strlen($label) > 120) {
            $this->placeMessage = 'Enter a pin label up to 120 characters.';

            return;
        }
        $point = isset($this->pinDraft['kind']) ? app(RideDevice::class)->mapCenter($this->pinDraft['id']) : $this->pinDraft;
        if (! RideSnapshot::hasCoordinates($point)) {
            $this->placeMessage = 'Choose a place on the map or use your location.';

            return;
        }
        $pin = ['label' => $label, 'latitude' => $point['latitude'], 'longitude' => $point['longitude']];
        if ($this->changePin(fn (RideApi $api) => $api->savePin($this->snapshot->id, $this->rideToken(), $pin))) {
            $this->cancelPin();
        }
    }

    public function cancelPin(): void
    {
        $this->pinDraft = $this->fixRequest = null;
        $this->pinLabel = $this->placeMessage = '';
    }

    public function removePin(string $id): void
    {
        $pin = $this->snapshot?->pin($id);
        $member = $pin['member_id'] ?? null;
        if ($member === null || ($member !== $this->snapshot->viewerId && ! $this->isLeader())) {
            return;
        }
        $target = $member === $this->snapshot->viewerId ? null : $member;
        if ($this->changePin(fn (RideApi $api) => $api->deletePin($this->snapshot->id, $this->rideToken(), $target)) && $target === null) {
            $this->cancelPin();
        }
    }

    private function changePin(Closure $request): bool
    {
        if ($this->snapshot?->status !== 'active' || $this->remainingRideTime() <= 0) {
            return false;
        }
        try {
            $response = $request(app(RideApi::class));
        } catch (ConnectionException) {
            $this->placeMessage = 'Could not confirm the pin change. Check your connection and retry.';

            return false;
        }
        if ($this->enrollmentDenied($response)) {
            return false;
        }
        if ($response->noContent()) {
            $this->placeMessage = '';
            $this->onResume();

            return true;
        }
        $this->placeMessage = 'Could not update the pin. Refresh the ride and try again.';
        if (in_array($response->status(), [401, 403, 404, 410], true)) {
            $this->onResume();
        }

        return false;
    }

    public function directions(?string $pinId = null): void
    {
        $snapshot = $this->snapshot;
        if ($snapshot?->status !== 'active') {
            return;
        }
        $point = $pinId === null ? $snapshot->checkpoint : $snapshot->pin($pinId);
        $remaining = $this->remainingRideTime();
        if ($point === null || $remaining <= 0) {
            return;
        }
        $opened = app(PrototypeGuidance::class)->openRide($snapshot, $point, $remaining, $this->origin, $this->rideToken());
        $this->placeMessage = $opened ? '' : 'Guidance is unavailable. Check the navigation settings and try again.';
    }

    private function remainingRideTime(): int
    {
        return $this->snapshot->expiresAt - $this->snapshot->serverTime - max(0, $this->elapsed() - $this->syncedAt);
    }

    public function focusRider(string $member): void
    {
        if (Str::isUlid($member)) {
            $this->mapFocus = 'rider-'.$member;
            $this->focusVersion++;
        }
    }

    private function guidanceWatching(): bool
    {
        return $this->snapshot !== null && app(PrototypeGuidance::class)->watching($this->snapshot->id);
    }

    private function clearPlaces(): void
    {
        $this->cancelPin();
        $this->mapFocus = null;
    }

    private function placeControls(): array
    {
        return [
            'pinDraft' => $this->pinDraft,
            'ownPin' => $this->snapshot?->ownPin(),
            'placeMessage' => $this->placeMessage,
            'mapFocus' => $this->mapFocus,
            'focusVersion' => $this->focusVersion,
            'isLeader' => $this->isLeader(),
        ];
    }
}
