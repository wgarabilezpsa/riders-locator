<?php

namespace App\NativeComponents;

use App\Concerns\RidePlaces;
use App\Concerns\SharesRideLocation;
use App\Services\RideApi;
use App\Services\RideDevice;
use App\Services\RideSnapshot;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Str;
use Illuminate\View\View;
use Native\Mobile\Attributes\Poll;
use Native\Mobile\Edge\NativeComponent;
use SensitiveParameter;

class PrivateRide extends NativeComponent
{
    use RidePlaces, SharesRideLocation;

    public string $rideCode = '';

    public string $displayName = '';

    private ?string $origin = null;

    private bool $storageReady = false;

    private array $record = [];

    private ?RideSnapshot $snapshot = null;

    private string $message = '';

    private bool $confirmLeaving = false;

    private int $syncedAt = 0;

    private int $nextPollAt = 0;

    private int $throttledUntil = 0;

    private int $failedPolls = 0;

    public function mount(): void
    {
        $this->needsEnrollment = false;
        $origin = app(RideApi::class)->origin();
        if ($origin !== $this->origin) {
            $this->clearSharing();
            $this->clearPlaces();
            $this->record = [];
            $this->snapshot = null;
            $this->storageReady = $this->confirmLeaving = false;
            $this->syncedAt = $this->nextPollAt = $this->throttledUntil = $this->failedPolls = 0;
            $this->rideCode = $this->displayName = $this->message = '';
        }
        $this->origin = $origin;
        if ($this->origin === null) {
            return;
        }

        $stored = app(RideDevice::class)->read();
        $this->storageReady = $stored !== null;
        if (! $this->storageReady) {
            $this->message = 'Could not open secure ride storage. Unlock your device and retry.';

            return;
        }

        $this->message = '';
        $this->record = ($stored['origin'] ?? null) === $this->origin ? $stored : [];
        if (isset($this->record['ride_id'])) {
            $this->restoreSharing($this->record['ride_id']);
        }
        $this->refresh();
    }

    public function join(): void
    {
        if (! $this->storageReady || $this->record !== []) {
            return;
        }

        $code = trim($this->rideCode);
        $name = trim($this->displayName);
        if (! preg_match('/\A[0-9]{8}\z/', $code) || $name === '' || mb_strlen($name) > 80) {
            $this->message = 'Enter an eight-digit ride code and a display name up to 80 characters.';

            return;
        }

        if (! $this->save(['code' => $code, 'display_name' => $name, 'key' => Str::random(48)])) {
            return;
        }

        $this->rideCode = $this->displayName = '';
        $this->submitJoin();
    }

    public function onResume(): void
    {
        if (app(RideApi::class)->origin() !== $this->origin) {
            $this->mount();

            return;
        }
        $this->nextPollAt = 0;
        $this->refresh();
    }

    public function retry(): void
    {
        if ($this->needsEnrollment) {
            $this->mount();

            return;
        }
        if (! $this->storageReady) {
            $this->mount();
        } elseif (isset($this->record['key'])) {
            $this->submitJoin();
        } else {
            $this->onResume();
        }
    }

    #[Poll(1000)]
    public function refresh(): void
    {
        if ($this->needsEnrollment || ! isset($this->record['ride_id'])) {
            return;
        }

        $tick = $this->elapsed();
        $this->pollPinLocation();
        if ($this->expireRoom($tick) || $tick < max($this->nextPollAt, $this->throttledUntil) || $this->guidanceWatching()) {
            return;
        }

        try {
            $response = app(RideApi::class)->snapshot($this->record['ride_id'], $this->record['member_token']);
        } catch (ConnectionException) {
            $this->pollFailed('Connection interrupted.');

            return;
        }

        if ($this->roomAccessEnded($response)) {
            return;
        }

        $snapshot = $response->successful()
            ? RideSnapshot::fromResponse($response->json(), $this->record['ride_id'])
            : null;
        if ($snapshot === null) {
            $this->respectRetryAfter($response);
            $this->pollFailed($response->status() === 429 ? 'The ride service is busy.' : 'Could not refresh the ride.');

            return;
        }

        $now = $this->elapsed();
        $this->snapshot = $snapshot;
        // The server sampled its clock during the request. Starting the estimate at send time bounds expiry conservatively.
        $this->syncedAt = $tick;
        $this->failedPolls = 0;
        $this->nextPollAt = $now + random_int(2200, 3200);
        $this->message = '';
        $this->expireRoom($now);
        if ($this->snapshot !== null) {
            $this->syncSharing();
        }
    }

    public function askToLeave(): void
    {
        $this->confirmLeaving = isset($this->record['ride_id']);
    }

    public function cancelLeaving(): void
    {
        $this->confirmLeaving = false;
    }

    public function leave(): void
    {
        if (! $this->confirmLeaving || ! isset($this->record['ride_id']) || $this->expireRoom($this->elapsed())) {
            return;
        }

        if ($this->elapsed() < $this->throttledUntil) {
            $this->message = 'The ride service is busy. Wait a moment and retry.';

            return;
        }

        try {
            if (isset($this->sharing['generation'])) {
                $this->stopSharing();
            }
            $response = app(RideApi::class)->leave($this->record['ride_id'], $this->record['member_token']);
        } catch (ConnectionException) {
            $this->message = 'Could not confirm that you left. Check your connection and retry.';

            return;
        }

        if ($response->successful()) {
            $this->clearRoom('You left the ride.');
        } elseif (! $this->roomAccessEnded($response)) {
            $this->respectRetryAfter($response);
            $this->message = 'Could not confirm that you left. Try again.';
        }
    }

    public function render(): View
    {
        $age = 0;
        if ($this->snapshot !== null) {
            $now = $this->elapsed();
            if (! $this->expireRoom($now)) {
                $age = max(0, $now - $this->syncedAt);
            }
        }

        $roster = $this->snapshot?->rosterAt($this->snapshot->serverTime + $age, $this->hideOwnLocation()) ?? [];

        return view('native.private-ride', [
            'needsEnrollment' => $this->needsEnrollment,
            'configured' => $this->origin !== null,
            'storageReady' => $this->storageReady,
            'pendingJoin' => isset($this->record['key']),
            'joined' => isset($this->record['ride_id']),
            'snapshot' => $this->snapshot,
            'syncAge' => intdiv($age, 1000),
            'roster' => $roster,
            'mapPoints' => $this->snapshot?->mapPoints($roster) ?? [],
            ...$this->sharingControls(),
            ...$this->placeControls(),
            'confirmLeaving' => $this->confirmLeaving,
            'message' => $this->message,
        ]);
    }

    private function submitJoin(): void
    {
        if ($this->elapsed() < $this->throttledUntil) {
            return;
        }

        try {
            $response = app(RideApi::class)->join($this->record);
        } catch (ConnectionException) {
            $this->message = 'Could not confirm the join. Retry to recover your membership.';

            return;
        }

        if ($this->enrollmentDenied($response)) {
            return;
        }
        $ride = $response->json('ride_id');
        $token = $response->json('member_token');
        if ($response->successful() && is_string($ride) && Str::isUlid($ride)
            && is_string($token) && preg_match('/\A[!-~]{16,512}\z/', $token)) {
            if ($this->save(['ride_id' => $ride, 'member_token' => $token])) {
                $this->refresh();
            }

            return;
        }

        $message = match ($response->json('code')) {
            'invalid_invite', 'invite_revoked', 'invite_expired' => 'This ride code is unavailable. Ask the leader for a current code.',
            'room_full' => 'This ride is full.',
            'replay_expired', 'replay_unavailable', 'idempotency_conflict' => 'Ask the leader to clear your previous entry and give you a current code.',
            'ride_closed' => 'This ride has ended.',
            default => $response->status() === 422 ? 'Check the ride code and display name, then try again.' : null,
        };
        if ($message !== null) {
            if ($this->save([])) {
                $this->message = $message;
            }

            return;
        }

        $this->respectRetryAfter($response);
        $this->message = $response->status() === 429
            ? 'Too many join attempts. Wait a moment and retry.'
            : 'Could not confirm the join. Retry to recover your membership.';
    }

    private function roomAccessEnded(Response $response): bool
    {
        if ($this->enrollmentDenied($response)) {
            return true;
        }
        $status = $response->status();
        if ($status !== 410 && ! in_array($status, [401, 403], true)
            && ! ($status === 404 && $response->json('code') === 'ride_not_found')) {
            return false;
        }

        $this->clearRoom($status === 410 ? 'This ride has ended.' : 'You no longer have access to this ride.');

        return true;
    }

    private function expireRoom(int $now): bool
    {
        if ($this->snapshot === null || $this->snapshot->serverTime + max(0, $now - $this->syncedAt) < $this->snapshot->expiresAt) {
            return false;
        }

        $this->clearRoom('This ride has expired.');

        return true;
    }

    private function isLeader(): bool
    {
        return false;
    }

    private function rideToken(): string
    {
        return $this->record['member_token'];
    }

    private function clearRoom(string $message): void
    {
        $this->clearPlaces();
        $this->clearSharing();
        $this->record = [];
        $this->snapshot = null;
        $this->confirmLeaving = false;
        $this->failedPolls = $this->throttledUntil = $this->nextPollAt = 0;
        $this->storageReady = $this->save([]);
        if ($this->storageReady) {
            $this->message = $message;
        }
    }

    private function save(#[SensitiveParameter] array $record): bool
    {
        if (! app(RideDevice::class)->write($record === [] ? [] : ['origin' => $this->origin] + $record)) {
            $this->message = 'Could not update secure ride storage. Try again.';

            return false;
        }

        $this->record = $record;

        return true;
    }

    private function respectRetryAfter(Response $response): void
    {
        if ($response->status() !== 429) {
            return;
        }

        $header = trim($response->header('Retry-After'));
        $seconds = ctype_digit($header) ? (int) $header : (strtotime($header) ?: time() + 3) - time();
        $now = $this->elapsed();
        $this->throttledUntil = $now + min(max(1, $seconds), intdiv(PHP_INT_MAX - $now, 1000)) * 1000;
    }

    private function pollFailed(string $message): void
    {
        $this->failedPolls = min($this->failedPolls + 1, 4);
        $this->nextPollAt = $this->elapsed() + min(30_000, 3000 * (2 ** $this->failedPolls));
        $this->message = $this->snapshot !== null ? $message.' The ride may be out of date.' : $message;
    }

    private function elapsed(): int
    {
        return app(RideDevice::class)->elapsedMilliseconds();
    }
}
