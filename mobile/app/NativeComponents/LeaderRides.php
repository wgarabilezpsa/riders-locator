<?php

namespace App\NativeComponents;

use App\Concerns\PlansRide;
use App\Concerns\RidePlaces;
use App\Concerns\SharesRideLocation;
use App\Services\RideApi;
use App\Services\RideDevice;
use App\Services\RideSnapshot;
use Closure;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Str;
use Illuminate\View\View;
use Native\Mobile\Attributes\Poll;
use Native\Mobile\Edge\NativeComponent;

class LeaderRides extends NativeComponent
{
    use PlansRide, RidePlaces, SharesRideLocation;

    public string $email = '';

    public string $password = '';

    public string $title = '';

    public string $displayName = '';

    public string $mode = 'Scooter';

    private ?string $origin = null;

    private bool $storageReady = false;

    private string $token = '';

    private ?string $ride = null;

    private ?RideSnapshot $snapshot = null;

    private int $syncedAt = 0;

    private int $retryAt = 0;

    private array $rides = [];

    private ?string $code = null;

    private bool $inviteActive = false;

    private ?string $pendingAction = null;

    private bool $showManagement = false;

    private ?string $selectedRider = null;

    private string $message = '';

    public function mount(): void
    {
        $this->needsEnrollment = false;
        $this->origin = app(RideApi::class)->origin();
        if ($this->origin === null) {
            return;
        }
        $stored = app(RideDevice::class)->read('leader');
        $this->storageReady = $stored !== null;
        if ($stored === null) {
            $this->message = 'Unlock your device and retry secure storage.';

            return;
        }
        if (($stored['origin'] ?? null) === $this->origin && is_string($stored['leader_token'] ?? null)) {
            $this->token = $stored['leader_token'];
            $this->ride = Str::isUlid($stored['ride_id'] ?? '') ? $stored['ride_id'] : null;
            if ($this->ride !== null) {
                $this->restoreSharing($this->ride);
            }
        }
        $this->refresh();
    }

    public function signIn(): void
    {
        if (! $this->storageReady || $this->token !== '') {
            return;
        }
        $email = trim($this->email);
        $password = $this->password;
        $this->password = '';
        if (! filter_var($email, FILTER_VALIDATE_EMAIL) || $password === '') {
            $this->message = 'Enter your leader email and password.';

            return;
        }
        $response = $this->send(fn (RideApi $api) => $api->signIn($email, $password), 'Could not sign in.');
        $token = $response?->json('leader_token');
        if (is_string($token) && preg_match('/\A[0-9]+\|[A-Za-z0-9_-]{16,128}\z/', $token)) {
            $this->token = $token;
            $this->email = '';
            if ($this->save()) {
                $this->refresh();
            } else {
                $this->send(fn (RideApi $api) => $api->signOut($token), 'Could not revoke the unsaved session.');
                $this->token = '';
            }
        } elseif ($response !== null) {
            $this->message = 'The ride API returned an invalid leader session.';
        }
    }

    public function signOut(): void
    {
        if ($this->token === '') {
            return;
        }
        if ($this->send(fn (RideApi $api) => $api->signOut($this->token), 'Could not sign out.') !== null) {
            $this->clearSession();
        }
    }

    public function retry(): void
    {
        if ($this->needsEnrollment) {
            // Keep a queued stop in secure storage for the restored session.
            $this->sharing = [];
            $this->clearRide();
            $this->token = '';
            $this->rides = [];
            $this->mount();

            return;
        }
        if (! $this->storageReady) {
            $this->mount();
        } else {
            $this->refresh();
        }
    }

    #[Poll(3000)]
    public function pollRide(): void
    {
        $this->pollSearch();
        $this->pollPinLocation();
        if ($this->ride !== null && ! $this->guidanceWatching()) {
            $this->refresh();
        }
    }

    public function onResume(): void
    {
        $this->refresh();
    }

    public function create(): void
    {
        if ($this->token === '' || $this->ride !== null) {
            return;
        }
        $title = trim($this->title);
        $name = trim($this->displayName);
        $mode = match ($this->mode) {
            'Scooter' => 'motor_scooter',
            'Motorcycle' => 'motorcycle',
            default => null,
        };
        if ($title === '' || mb_strlen($title) > 120 || $name === '' || mb_strlen($name) > 80
            || $this->stops === [] || $mode === null) {
            $this->message = 'Enter a ride title and display name, then add at least one stop.';

            return;
        }
        $response = $this->send(fn (RideApi $api) => $api->createRide($this->token, [
            'title' => $title, 'display_name' => $name, 'mode' => $mode,
            'stops' => $this->stops,
        ]), 'Could not confirm creation. Refresh your rides before trying again.');
        $id = $response?->json('ride_id');
        if (is_string($id) && Str::isUlid($id)) {
            $this->title = '';
            $this->openRide($id, $this->inviteCode($response->json('code')));
        }
    }

    public function open(string $id): void
    {
        if ($this->token !== '' && Str::isUlid($id)) {
            $this->openRide($id);
        }
    }

    public function showRides(): void
    {
        if (isset($this->sharing['generation'])) {
            $this->stopSharing();
            if (isset($this->sharing['stop'])) {
                return;
            }
        }
        $this->clearRide();
        if ($this->save()) {
            $this->refresh();
        }
    }

    public function replaceInvite(): void
    {
        $response = $this->change('replace-invite');
        if ($response !== null) {
            $this->code = $this->inviteCode($response->json('code'));
            $this->refresh();
        }
    }

    public function revokeInvite(): void
    {
        if ($this->change('revoke-invite') !== null) {
            $this->code = null;
            $this->refresh();
        }
    }

    public function copyInvite(): void
    {
        if ($this->code !== null && $this->usableSnapshot() !== null) {
            $this->message = app(RideDevice::class)->copyInvite($this->code) ? 'Ride code copied.' : 'Could not copy the ride code.';
        }
    }

    public function start(): void
    {
        if ($this->change('start') !== null) {
            $this->refresh();
        }
    }

    public function toggleManagement(): void
    {
        $this->showManagement = ! $this->showManagement;
        if (! $this->showManagement) {
            $this->cancel();
        }
    }

    public function setSweep(string $member): void
    {
        if (Str::isUlid($member) && $this->change('sweep', $member) !== null) {
            $this->refresh();
        }
    }

    public function clearSweep(): void
    {
        if ($this->change('sweep') !== null) {
            $this->refresh();
        }
    }

    public function askRemove(string $member): void
    {
        if (Str::isUlid($member) && $this->usableSnapshot() !== null) {
            $this->selectedRider = $member;
            $this->pendingAction = 'remove';
        }
    }

    public function askEnd(): void
    {
        if ($this->usableSnapshot() !== null) {
            $this->pendingAction = 'end';
        }
    }

    public function cancel(): void
    {
        $this->pendingAction = $this->selectedRider = null;
    }

    public function confirm(): void
    {
        $action = $this->pendingAction;
        if ($action === null || $this->change($action, $action === 'remove' ? $this->selectedRider : null) === null) {
            return;
        }
        $this->cancel();
        $this->code = null;
        if ($action === 'end') {
            $this->clearSharing();
            $this->showRides();
            $this->message = 'Ride ended.';
        } else {
            $this->refresh();
            $this->message = 'Rider removed and ride code revoked.';
        }
    }

    public function render(): View
    {
        $snapshot = $this->usableSnapshot();
        $age = $snapshot === null ? 0 : max(0, $this->elapsed() - $this->syncedAt);
        $roster = $snapshot?->rosterAt($snapshot->serverTime + $age, $this->hideOwnLocation()) ?? [];

        return view('native.leader-rides', [
            'needsEnrollment' => $this->needsEnrollment,
            'configured' => $this->origin !== null, 'storageReady' => $this->storageReady,
            'signedIn' => $this->token !== '', 'inRide' => $this->ride !== null,
            'message' => $this->message, 'rides' => $this->rides,
            'snapshot' => $snapshot, 'code' => $snapshot === null ? null : $this->code,
            'inviteActive' => $this->inviteActive,
            'syncAge' => intdiv($age, 1000),
            'roster' => $roster,
            ...$this->sharingControls(),
            ...$this->placeControls(),
            'mapPoints' => $snapshot?->mapPoints($roster) ?? [],
            'canManage' => $snapshot?->status === 'lobby' || $this->showManagement,
            'pendingAction' => $this->pendingAction,
            'stops' => $this->stops,
            'results' => $this->results,
            'preview' => $this->preview,
            'plannerMessage' => $this->plannerMessage,
        ]);
    }

    private function refresh(): void
    {
        if ($this->token === '') {
            return;
        }
        $sentAt = $this->elapsed();
        if ($this->ride === null) {
            $response = $this->send(fn (RideApi $api) => $api->listRides($this->token), 'Could not load your rides.');
            $rides = $response?->json('rides');
            if (is_array($rides)) {
                $this->rides = array_filter($rides, static fn (mixed $ride): bool => is_string($ride['id'] ?? null)
                    && Str::isUlid($ride['id']) && is_string($ride['title'] ?? null) && is_string($ride['status'] ?? null));
            }

            return;
        }
        $response = $this->send(fn (RideApi $api) => $api->snapshot($this->ride, $this->token), 'Could not refresh the ride.');
        if ($response === null) {
            return;
        }
        $snapshot = RideSnapshot::fromResponse($response->json(), $this->ride);
        if ($snapshot === null) {
            $this->message = 'The ride API returned an invalid roster.';

            return;
        }
        $this->snapshot = $snapshot;
        $this->stops = $snapshot->stops;
        if ($snapshot->status === 'active') {
            $this->resetPlace();
        }
        $this->syncedAt = $sentAt;
        $this->syncSharing();
        $this->inviteActive = $response->json('invite_active') === true;
        if (! $this->inviteActive) {
            $this->code = null;
        }
    }

    private function openRide(string $id, ?string $code = null): void
    {
        $this->clearRide();
        $this->ride = $id;
        $this->restoreSharing($id);
        $this->code = $code;
        if ($this->save()) {
            $this->refresh();
        }
    }

    private function change(string $action, ?string $member = null): ?Response
    {
        if ($this->ride === null || $this->usableSnapshot() === null) {
            return null;
        }

        return $this->send(fn (RideApi $api) => $api->manage($this->ride, $this->token, $action, $member), 'Could not confirm the ride change.');
    }

    private function send(Closure $request, string $failure): ?Response
    {
        if ($this->needsEnrollment || $this->elapsed() < $this->retryAt) {
            return null;
        }
        try {
            $response = $request(app(RideApi::class));
        } catch (ConnectionException) {
            $this->message = $failure.' Check your connection.';
            $this->retryAt = $this->elapsed() + 5000;

            return null;
        }
        if ($response->successful()) {
            $this->message = '';

            return $response;
        }
        if ($this->enrollmentDenied($response)) {
            return null;
        }
        if ($response->status() === 401 && $this->token !== '') {
            $this->clearSession();
            $this->message = 'Sign in again to manage your rides.';
        } elseif ($response->json('code') === 'ride_closed' || $response->json('code') === 'ride_not_found') {
            $this->clearRide();
            $this->save();
            $this->message = 'This ride is unavailable. Refresh your rides to continue.';
        } elseif ($response->json('code') === 'pin_changed') {
            $this->message = 'The pin changed. Check its new position before trying again.';
        } elseif ($response->json('code') === 'itinerary_changed') {
            $this->message = 'The itinerary changed. Check the latest stops before trying again.';
        } elseif ($response->status() === 429) {
            $retry = trim($response->header('Retry-After'));
            $seconds = ctype_digit($retry) ? (int) $retry : (strtotime($retry) ?: time() + 5) - time();
            $now = $this->elapsed();
            $this->retryAt = $now + min(max(1, $seconds), intdiv(PHP_INT_MAX - $now, 1000)) * 1000;
            $this->message = 'The ride service is busy. Try again shortly.';
        } else {
            $this->message = $failure;
        }

        return null;
    }

    public function promotePin(string $id): void
    {
        $snapshot = $this->usableSnapshot();
        $pin = $snapshot?->pin($id);
        if ($snapshot?->status !== 'active' || ! isset($pin['revision'])) {
            return;
        }
        $this->submitItineraryChange($snapshot, fn (RideApi $api, int $revision) => $api->promotePin(
            $snapshot->id, $this->token, $pin, $revision
        ));
    }

    private function isLeader(): bool
    {
        return true;
    }

    private function rideToken(): string
    {
        return $this->token;
    }

    private function clearRide(): void
    {
        $this->resetPlace();
        $this->clearPlaces();
        $this->stops = [];
        $this->clearSharing();
        $this->ride = $this->snapshot = $this->code = null;
        $this->inviteActive = false;
        $this->showManagement = false;
        $this->cancel();
    }

    private function clearSession(): void
    {
        $this->clearRide();
        $this->token = '';
        $this->rides = [];
        $this->storageReady = $this->save();
    }

    private function save(): bool
    {
        $record = $this->token === '' ? [] : ['origin' => $this->origin, 'leader_token' => $this->token, 'ride_id' => $this->ride];
        if (! app(RideDevice::class)->write($record, 'leader')) {
            $this->message = 'Could not update secure leader storage.';

            return false;
        }

        return true;
    }

    private function usableSnapshot(): ?RideSnapshot
    {
        if ($this->snapshot !== null && $this->snapshot->serverTime + $this->elapsed() - $this->syncedAt >= $this->snapshot->expiresAt) {
            $this->clearRide();
            $this->save();
            $this->message = 'This ride has expired.';
        }

        return $this->snapshot;
    }

    private function inviteCode(mixed $code): ?string
    {
        return is_string($code) && preg_match('/\A[0-9]{8}\z/', $code) ? $code : null;
    }

    private function elapsed(): int
    {
        return app(RideDevice::class)->elapsedMilliseconds();
    }
}
