<?php

namespace App\Services;

use Illuminate\Support\Str;

final readonly class RideSnapshot
{
    private function __construct(
        public string $id,
        public string $title,
        public string $status,
        public int $expiresAt,
        public int $serverTime,
        public int $capacity,
        public int $remainingPlaces,
        public ?array $checkpoint,
        public array $stops,
        public ?int $currentStop,
        public string $mode,
        public ?string $viewerId,
        public ?string $generation,
        private array $members,
        public array $pins,
    ) {}

    public static function fromResponse(mixed $data, string $rideId): ?self
    {
        $ride = $data['ride'] ?? null;
        $members = $data['members'] ?? null;
        $serverTime = $data['server_time'] ?? null;
        $checkpoint = $data['checkpoint'] ?? null;
        // Older servers omit both fields and enforce the original 20-place limit.
        $legacy = is_array($ride) && ! array_key_exists('capacity', $ride) && ! array_key_exists('remaining_places', $ride);
        $capacity = $legacy ? 20 : ($ride['capacity'] ?? null);

        if (! is_string($ride['id'] ?? null) || strcasecmp($ride['id'], $rideId) !== 0
            || ! is_string($ride['title'] ?? null) || ! in_array($ride['status'] ?? null, ['lobby', 'active'], true)
            || ! is_int($ride['expires_at'] ?? null) || ! is_int($serverTime) || $serverTime <= 0
            || ! is_int($capacity) || $capacity < 2 || $capacity > 255
            || ! is_array($members) || ! array_is_list($members) || count($members) > $capacity
            || (! $legacy && ($ride['remaining_places'] ?? null) !== $capacity - count($members))
            || ($checkpoint !== null && (! self::hasCoordinates($checkpoint) || ! is_string($checkpoint['label'] ?? null)))) {
            return null;
        }

        if ($checkpoint !== null && isset($checkpoint['address']) && ! is_string($checkpoint['address'])) {
            return null;
        }

        foreach ($members as $member) {
            if (! is_string($member['id'] ?? null) || ! Str::isUlid($member['id'])
                || ! is_string($member['display_name'] ?? null) || ! is_bool($member['sharing'] ?? null)
                || ! in_array($member['role'] ?? null, ['leader', 'sweep', 'rider'], true)) {
                return null;
            }
        }

        $pins = $data['pins'] ?? [];
        if (! is_array($pins) || ! array_is_list($pins) || count($pins) > $capacity) {
            return null;
        }
        foreach ($pins as $pin) {
            if (! self::hasCoordinates($pin) || ! is_string($pin['id'] ?? null) || ! Str::isUlid($pin['id'])
                || ! is_string($pin['label'] ?? null) || ! is_string($pin['author'] ?? '')
                || (isset($pin['member_id']) && (! is_string($pin['member_id']) || ! Str::isUlid($pin['member_id'])))
                || (isset($pin['revision']) && (! is_int($pin['revision']) || $pin['revision'] < 1))) {
                return null;
            }
        }

        $viewer = $data['viewer']['member_id'] ?? null;
        $generation = $data['viewer']['generation'] ?? null;
        if (($viewer !== null && (! is_string($viewer) || ! Str::isUlid($viewer)))
            || ($generation !== null && (! is_string($generation) || ! Str::isUlid($generation)))) {
            return null;
        }

        $stops = $data['stops'] ?? ($checkpoint === null ? [] : [$checkpoint]);
        $current = array_key_exists('current_stop', $data) ? $data['current_stop'] : 0;
        $mode = $ride['mode'] ?? 'motor_scooter';
        if (! in_array($mode, ['motor_scooter', 'motorcycle'], true)
            || ! is_array($stops) || ! array_is_list($stops) || count($stops) > 20
            || ($current !== null && (! is_int($current) || $current < 0 || ($stops !== [] && ! isset($stops[$current]))))) {
            return null;
        }
        foreach ($stops as $stop) {
            if (! self::hasCoordinates($stop) || ! is_string($stop['label'] ?? null)
                || (isset($stop['address']) && ! is_string($stop['address']))) {
                return null;
            }
        }

        return new self(
            $ride['id'], $ride['title'], $ride['status'], $ride['expires_at'], $serverTime,
            $capacity, $capacity - count($members), $checkpoint, $stops, $current, $mode,
            $viewer, $generation, $members, $pins,
        );
    }

    public function pin(string $id): ?array
    {
        foreach ($this->pins as $pin) {
            if ($pin['id'] === $id) {
                return $pin;
            }
        }

        return null;
    }

    public function ownPin(): ?array
    {
        foreach ($this->pins as $pin) {
            if ($this->viewerId !== null && ($pin['member_id'] ?? null) === $this->viewerId) {
                return $pin;
            }
        }

        return null;
    }

    public function mapPoints(array $roster): array
    {
        $points = [];
        if ($this->currentStop === null && $this->checkpoint !== null) {
            $points[] = $this->mapPoint('checkpoint', 'checkpoint', $this->checkpoint['label'], 'Official regroup point', $this->checkpoint);
        }
        foreach ($this->stops as $index => $stop) {
            $number = $index + 1;
            $current = $index === $this->currentStop;
            $points[] = $this->mapPoint('stop-'.$number, $current ? 'checkpoint' : 'stop-'.$number, $stop['label'],
                $current ? 'Official regroup point' : 'Stop '.$number, $stop);
        }
        foreach ($roster as $rider) {
            $position = $rider['position'];
            if ($position !== null) {
                $kind = $position['status'] === 'Live' ? $rider['role'] : 'stale';
                $detail = ucfirst($rider['role']).' · '.$position['status'].($position['approximate'] ? ' · Approximate' : '');
                $points[] = $this->mapPoint('rider-'.$rider['id'], $kind, $rider['name'], $detail, $position);
            }
        }
        foreach ($this->pins as $pin) {
            $points[] = $this->mapPoint('pin-'.$pin['id'], 'pin', $pin['label'], $pin['author'] ?? 'Member pin', $pin);
        }

        return $points;
    }

    private function mapPoint(string $id, string $kind, string $label, string $detail, array $position): array
    {
        return [
            'id' => $id,
            'kind' => $kind,
            'label' => $label,
            'detail' => $detail,
            'latitude' => (float) $position['latitude'],
            'longitude' => (float) $position['longitude'],
        ];
    }

    public function rosterAt(int $serverTime, bool $hideOwnLocation = false): array
    {
        $roster = [];
        foreach ($this->members as $member) {
            $fix = $member['location'] ?? null;
            $sharing = $member['sharing'] && ! ($hideOwnLocation && $member['id'] === $this->viewerId);
            $position = $this->status === 'active' && $sharing ? $this->positionAt($fix, $serverTime) : null;

            $roster[] = [
                'id' => $member['id'],
                'name' => $member['display_name'],
                'role' => $member['role'],
                'status' => $position['status'] ?? ($sharing ? 'Location unavailable' : 'Sharing off'),
                'position' => $position,
            ];
        }

        return $roster;
    }

    private function positionAt(mixed $fix, int $serverTime): ?array
    {
        if (! self::hasCoordinates($fix) || ! is_int($fix['expires_at'] ?? null)
            || ! is_int($fix['captured_at'] ?? null) || ! is_int($fix['received_at'] ?? null)
            || ! is_numeric($fix['accuracy'] ?? null) || ! is_finite((float) $fix['accuracy']) || $fix['accuracy'] < 0) {
            return null;
        }

        $capturedAt = min($fix['captured_at'], $fix['received_at']);
        if ($serverTime >= min($fix['expires_at'], $capturedAt + 300_000)) {
            return null;
        }

        $age = max(0, $serverTime - $capturedAt);

        return [
            'status' => $age <= 20_000 ? 'Live' : 'Last seen',
            'age' => intdiv($age, 1000),
            'latitude' => $fix['latitude'],
            'longitude' => $fix['longitude'],
            'approximate' => $fix['accuracy'] >= 100,
        ];
    }

    public static function hasCoordinates(mixed $point): bool
    {
        return is_array($point) && is_numeric($point['latitude'] ?? null) && is_numeric($point['longitude'] ?? null)
            && abs((float) $point['latitude']) <= 90 && abs((float) $point['longitude']) <= 180;
    }
}
