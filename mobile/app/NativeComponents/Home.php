<?php

namespace App\NativeComponents;

use App\Services\PrototypeApi;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\View\View;
use Native\Mobile\Attributes\Poll;
use Native\Mobile\Edge\NativeComponent;

class Home extends NativeComponent
{
    public string $runId = '';

    public string $participantToken = '';

    public string $label = '';

    public string $latitude = '';

    public string $longitude = '';

    private ?string $activeRun = null;

    private string $token = '';

    private array $snapshot = [];

    private string $message = '';

    private int $receivedAt = 0;

    private int $receivedTick = 0;

    private int $retryAt = 0;

    public function connect(): void
    {
        if ($this->activeRun !== null || ! app(PrototypeApi::class)->isConfigured()) {
            return;
        }

        $run = strtoupper(trim($this->runId));
        $token = trim($this->participantToken);
        $this->participantToken = '';
        if (! preg_match('/\A[0-7][0-9A-HJKMNP-TV-Z]{25}\z/', $run) || ! preg_match('/\A[a-f0-9]{64}\z/', $token)) {
            $this->message = 'Enter the run ID and participant token issued for this test.';

            return;
        }

        $this->activeRun = $run;
        $this->token = $token;
        $this->refresh();
    }

    public function disconnect(): void
    {
        $this->activeRun = null;
        $this->token = '';
        $this->participantToken = '';
        $this->snapshot = [];
        $this->message = '';
        $this->label = '';
        $this->latitude = '';
        $this->longitude = '';
        $this->retryAt = 0;
    }

    #[Poll(3000)]
    public function refresh(): void
    {
        $this->clearExpiredRun();
        if ($this->activeRun === null || hrtime(true) < $this->retryAt) {
            return;
        }

        try {
            $response = app(PrototypeApi::class)->snapshot($this->activeRun, $this->token);
        } catch (ConnectionException) {
            $this->message = 'Connection interrupted. Retrying shortly.';
            $this->retryAt = hrtime(true) + 9_000_000_000;

            return;
        }

        if ($this->handleFailure($response)) {
            return;
        }

        $snapshot = $response->json();
        if (! is_array($snapshot) || ! is_int($snapshot['server_time'] ?? null) || ! is_int($snapshot['expires_at'] ?? null)) {
            $this->message = 'The server returned an invalid test snapshot.';

            return;
        }

        $this->snapshot = $snapshot;
        $this->receivedAt = now()->getTimestampMs();
        $this->receivedTick = hrtime(true);
        $this->message = '';
    }

    public function saveDestination(): void
    {
        $this->clearExpiredRun();
        if ($this->activeRun === null || $this->snapshot === []) {
            return;
        }

        try {
            $response = app(PrototypeApi::class)->setDestination($this->activeRun, $this->token, [
                'label' => trim($this->label),
                'latitude' => trim($this->latitude),
                'longitude' => trim($this->longitude),
            ]);
        } catch (ConnectionException) {
            $this->message = 'Could not save the destination. Check the connection and try again.';

            return;
        }

        if ($response->status() === 422) {
            $this->message = 'Enter a label and valid latitude and longitude.';

            return;
        }

        if (! $this->handleFailure($response)) {
            $this->snapshot['destination'] = $response->json('destination');
            $this->message = 'Destination shared.';
        }
    }

    public function render(): View
    {
        $this->clearExpiredRun();
        $location = $this->snapshot['location'] ?? null;
        $time = $this->estimatedServerTime();
        if ($location !== null && $location['expires_at'] <= $time) {
            $this->snapshot['location'] = null;
            $location = null;
        }

        $age = $location === null ? null : max(0, $time - min($location['captured_at'], $location['received_at']));

        return view('native.home', [
            'configured' => app(PrototypeApi::class)->isConfigured(),
            'connected' => $this->activeRun !== null,
            'synced' => $this->snapshot !== [],
            'message' => $this->message,
            'destination' => $this->snapshot['destination'] ?? null,
            'location' => $location,
            'sharing' => $this->snapshot['sharing'] ?? false,
            'live' => $age !== null && $age <= 20_000,
            'age' => $age === null ? null : intdiv($age, 1000),
            'syncAge' => $this->snapshot === [] ? null : intdiv($time - $this->snapshot['server_time'], 1000),
        ]);
    }

    private function clearExpiredRun(): void
    {
        if ($this->snapshot !== [] && $this->estimatedServerTime() >= $this->snapshot['expires_at']) {
            $this->disconnect();
            $this->message = 'This test run has expired.';
        }
    }

    private function estimatedServerTime(): int
    {
        return ($this->snapshot['server_time'] ?? 0) + max(
            now()->getTimestampMs() - $this->receivedAt,
            intdiv(hrtime(true) - $this->receivedTick, 1_000_000),
        );
    }

    private function handleFailure(Response $response): bool
    {
        if ($response->successful()) {
            return false;
        }

        if (in_array($response->status(), [401, 403, 404, 410], true)) {
            $this->disconnect();
            $this->message = $response->status() === 410 ? 'This test run has expired.' : 'This test run is unavailable. Check the run ID and token.';

            return true;
        }

        $this->message = 'The server is temporarily unavailable. Retrying shortly.';
        $seconds = $response->status() === 429 ? max(3, (int) $response->header('Retry-After')) : 9;
        $this->retryAt = hrtime(true) + $seconds * 1_000_000_000;

        return true;
    }
}
