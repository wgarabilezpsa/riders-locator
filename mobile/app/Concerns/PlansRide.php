<?php

namespace App\Concerns;

use App\Services\RideApi;
use App\Services\RideDevice;
use App\Services\RideSnapshot;
use Closure;
use Illuminate\Support\Str;

trait PlansRide
{
    public string $place = '';

    private array $stops = [];

    private array $results = [];

    private ?array $search = null;

    private ?array $preview = null;

    private string $plannerMessage = '';

    public function searchPlaces(): void
    {
        $query = trim($this->place);
        if (! $this->canPlan() || $query === '' || mb_strlen($query) > 120) {
            $this->plannerMessage = 'Enter a place name or address up to 120 characters.';

            return;
        }
        $this->results = [];
        $this->preview = null;
        $this->search = ['id' => Str::random(24), 'query' => $query, 'started' => $this->elapsed()];
        $this->pollSearch();
    }

    private function pollSearch(): void
    {
        if ($this->search === null) {
            return;
        }
        $query = $this->search['query'];
        if (trim($this->place) !== $query) {
            $this->search = null;

            return;
        }
        $places = app(RideDevice::class)->searchPlaces($this->search['id'], $query);
        if ($places === null && $this->elapsed() - $this->search['started'] < 12_000) {
            $this->plannerMessage = 'Searching for '.$query.'…';

            return;
        }

        $this->search = null;
        foreach ($places ?? [] as $point) {
            if (RideSnapshot::hasCoordinates($point) && is_string($point['address'] ?? null)) {
                $this->results[] = ['label' => $query, 'address' => $point['address'],
                    'latitude' => $point['latitude'], 'longitude' => $point['longitude']];
            }
        }
        $this->plannerMessage = $this->results === [] ? 'No matching places. Add a city to your search or choose a point on the map.' : '';
    }

    public function previewPlace(int $index): void
    {
        if (! isset($this->results[$index]) || ! $this->canPlan()) {
            return;
        }
        $this->preview = $this->results[$index] + ['id' => Str::random(24), 'kind' => 'picker'];
        $this->plannerMessage = '';
    }

    public function chooseOnMap(): void
    {
        $label = trim($this->place);
        if (! $this->canPlan() || $label === '' || mb_strlen($label) > 120) {
            $this->plannerMessage = 'Name the stop before choosing a point on the map.';

            return;
        }
        $this->search = null;
        $this->results = [];
        $last = $this->stops[array_key_last($this->stops)] ?? null;
        $this->preview = [
            'id' => Str::random(24), 'kind' => $last === null ? 'world' : 'picker',
            'label' => $label, 'address' => null,
            'latitude' => $last['latitude'] ?? 0, 'longitude' => $last['longitude'] ?? 0,
        ];
        $this->plannerMessage = '';
    }

    public function addStop(): void
    {
        if ($this->preview === null || ! $this->canPlan()) {
            return;
        }
        $center = app(RideDevice::class)->mapCenter($this->preview['id']);
        if (! RideSnapshot::hasCoordinates($center)) {
            $this->plannerMessage = 'Wait for the map to load and try again.';

            return;
        }
        $stops = $this->stops;
        $stops[] = [
            'label' => $this->preview['label'],
            'address' => $this->selectedAddress($center),
            'latitude' => $center['latitude'], 'longitude' => $center['longitude'],
        ];
        if ($this->saveStops($stops)) {
            $this->resetPlace();
        }
    }

    private function selectedAddress(array $center): ?string
    {
        // A moved crosshair can point to a different place than the geocoder result.
        foreach (['latitude', 'longitude'] as $coordinate) {
            if (round((float) $center[$coordinate], 6) !== round((float) $this->preview[$coordinate], 6)) {
                return null;
            }
        }

        return $this->preview['address'];
    }

    public function resetPlace(): void
    {
        $this->search = $this->preview = null;
        $this->place = $this->plannerMessage = '';
        $this->results = [];
    }

    public function moveStop(int $index, int $direction): void
    {
        $target = $index + $direction;
        if (! in_array($direction, [-1, 1], true) || ! isset($this->stops[$index], $this->stops[$target])) {
            return;
        }
        $stops = $this->stops;
        [$stops[$index], $stops[$target]] = [$stops[$target], $stops[$index]];
        $this->saveStops($stops);
    }

    public function removeStop(int $index): void
    {
        if (isset($this->stops[$index]) && ($this->ride === null || count($this->stops) > 1)) {
            $stops = $this->stops;
            array_splice($stops, $index, 1);
            $this->saveStops($stops);
        }
    }

    public function selectStop(int $index): void
    {
        $snapshot = $this->usableSnapshot();
        if ($snapshot?->status !== 'active' || ! isset($snapshot->stops[$index]) || $snapshot->currentStop === $index) {
            return;
        }
        $this->submitItineraryChange($snapshot, fn (RideApi $api, int $revision) => $api->selectStop(
            $snapshot->id, $this->token, $index, $revision
        ));
    }

    private function canPlan(): bool
    {
        return $this->token !== '' && count($this->stops) < 20 && ($this->ride === null || $this->usableSnapshot()?->status === 'lobby');
    }

    private function saveStops(array $stops): bool
    {
        if ($this->ride === null) {
            $this->stops = $stops;

            return true;
        }
        $snapshot = $this->usableSnapshot();
        if ($snapshot?->status !== 'lobby') {
            return false;
        }

        return $this->submitItineraryChange($snapshot, fn (RideApi $api, int $revision) => $api->updateItinerary(
            $snapshot->id, $this->token, $stops, $revision
        ));
    }

    private function submitItineraryChange(RideSnapshot $snapshot, Closure $change): bool
    {
        $revision = $snapshot->checkpoint['revision'] ?? null;
        if (! is_int($revision) || $revision < 1) {
            $this->message = 'Refresh the ride to get the latest itinerary before editing.';

            return false;
        }

        $response = $this->send(fn (RideApi $api) => $change($api, $revision),
            'Could not confirm the itinerary. Check the latest stops before retrying.');
        $failure = $this->message;
        $this->refresh();
        if ($response === null && $this->snapshot !== null && $this->message === '') {
            $this->message = $failure;
        }

        return $response !== null;
    }
}
