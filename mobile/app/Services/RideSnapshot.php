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
        public ?array $checkpoint,
        private array $members,
        private array $pins,
    ) {}

    public static function fromResponse(mixed $data, string $rideId): ?self
    {
        $ride = $data['ride'] ?? null;
        $members = $data['members'] ?? null;
        $serverTime = $data['server_time'] ?? null;
        $checkpoint = $data['checkpoint'] ?? null;

        if (! is_string($ride['id'] ?? null) || strcasecmp($ride['id'], $rideId) !== 0
            || ! is_string($ride['title'] ?? null) || ! in_array($ride['status'] ?? null, ['lobby', 'active'], true)
            || ! is_int($ride['expires_at'] ?? null) || ! is_int($serverTime) || $serverTime <= 0
            || ! is_array($members) || ! array_is_list($members) || count($members) > 20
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
        $pins = is_array($pins) ? array_slice($pins, 0, 20) : [];

        return new self($ride['id'], $ride['title'], $ride['status'], $ride['expires_at'], $serverTime, $checkpoint, $members, $pins);
    }

    public function mapPoints(array $roster): array
    {
        $points = [];
        if ($this->checkpoint !== null) {
            $points[] = $this->mapPoint('checkpoint', 'checkpoint', $this->checkpoint['label'], 'Official regroup point', $this->checkpoint);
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
            if (self::hasCoordinates($pin) && is_string($pin['id'] ?? null) && is_string($pin['label'] ?? null)) {
                $points[] = $this->mapPoint('pin-'.$pin['id'], 'pin', $pin['label'], 'Member pin', $pin);
            }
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

    public function rosterAt(int $serverTime): array
    {
        $roster = [];
        foreach ($this->members as $member) {
            $fix = $member['location'] ?? null;
            $position = $this->status === 'active' && $member['sharing'] ? $this->positionAt($fix, $serverTime) : null;

            $roster[] = [
                'id' => $member['id'],
                'name' => $member['display_name'],
                'role' => $member['role'],
                'status' => $position['status'] ?? ($member['sharing'] ? 'Location unavailable' : 'Sharing off'),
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

    private static function hasCoordinates(mixed $point): bool
    {
        return is_array($point) && is_numeric($point['latitude'] ?? null) && is_numeric($point['longitude'] ?? null)
            && abs((float) $point['latitude']) <= 90 && abs((float) $point['longitude']) <= 180;
    }
}
