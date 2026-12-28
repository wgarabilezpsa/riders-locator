<?php

namespace App\NativeComponents;

use App\Services\RideApi;
use App\Services\RideDevice;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\View\View;
use Native\Mobile\Edge\NativeComponent;

class PilotAccess extends NativeComponent
{
    public string $address = '';

    public string $deviceKey = '';

    private string $message = '';

    private array $record = [];

    public function mount(): void
    {
        $this->record = app(RideDevice::class)->read('pilot') ?? [];
        $this->address = $this->record['pending']['origin'] ?? $this->record['origin'] ?? '';
    }

    public function connect(): void
    {
        if (! config('rides.pilot_enrollment')) {
            return;
        }
        $api = app(RideApi::class);
        $origin = $api->normalizeOrigin($this->address);
        $code = trim($this->deviceKey);
        $this->deviceKey = '';
        if ($origin === null) {
            $this->message = 'Enter the full HTTPS address for your ride group.';

            return;
        }

        $device = app(RideDevice::class);
        $pending = $this->record['pending'] ?? [];
        $key = $pending['key'] ?? $this->record['key'] ?? null;
        if ($code !== '') {
            if (! preg_match('/\A[0-9]{12}\z/', $code)) {
                $this->message = 'Enter all 12 digits of your device key.';

                return;
            }
            if (($pending['origin'] ?? null) !== $origin || ! isset($pending['key'])) {
                $key = bin2hex(random_bytes(32));
                $record = $this->record;
                $record['pending'] = ['origin' => $origin, 'key' => $key];
                if (! $device->write($record, 'pilot')) {
                    $this->message = 'Unlock your device and try again.';

                    return;
                }
                $this->record = $record;
            }
        } elseif ($key === null) {
            $this->message = 'Enter your 12-digit device key.';

            return;
        }

        try {
            $response = $api->pilotAccess($origin, $key, $code === '' ? null : $code);
        } catch (ConnectionException) {
            $this->message = 'Connection interrupted. Tap Connect again to check this device.';

            return;
        }
        if (! $response->noContent() || $response->header('X-Riders-Pilot-Access') !== 'ok') {
            $this->message = match ($response->status()) {
                409 => 'This device key has already been used. Ask for a new key.',
                403 => $code === '' ? 'Enter a new device key to connect.' : 'Check your device key and try again.',
                429 => 'Too many attempts. Wait a minute and try again.',
                default => 'Could not connect. Check the address and try again.',
            };
            if ($response->status() === 409 && $response->json('code') === 'device_already_enrolled') {
                $this->message = 'This device is already enrolled. Leave the key blank and tap Connect.';

                return;
            }
            if (in_array($response->status(), [403, 409], true)) {
                unset($this->record['pending']);
                $device->write($this->record, 'pilot');
            }

            return;
        }
        $record = ['origin' => $origin, 'key' => $key];
        if (! $device->write($record, 'pilot')) {
            $this->message = 'Could not save the connection. Tap Connect again.';

            return;
        }

        $this->record = $record;
        $this->back();
    }

    public function useUsb(): void
    {
        $record = $this->record;
        unset($record['origin']);
        if (config('rides.pilot_enrollment') && app(RideDevice::class)->write($record, 'pilot')) {
            $this->back();

            return;
        }
        $this->message = 'Could not switch to the USB pilot address.';
    }

    public function render(): View
    {
        return view('native.pilot-access', [
            'enabled' => (bool) config('rides.pilot_enrollment'),
            'enrolled' => isset($this->record['key']) || isset($this->record['pending']),
            'message' => $this->message,
        ]);
    }
}
