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

    public function mount(): void
    {
        $this->address = app(RideDevice::class)->read('pilot')['origin'] ?? '';
    }

    public function connect(): void
    {
        if (! config('rides.pilot_enrollment')) {
            return;
        }
        $api = app(RideApi::class);
        $origin = $api->normalizeOrigin($this->address);
        $key = trim($this->deviceKey);
        $this->deviceKey = '';
        if ($origin === null || ! preg_match('/\A[a-f0-9]{64}\z/', $key)) {
            $this->message = 'Enter the pilot HTTPS address and the device key provided for this tablet.';

            return;
        }

        try {
            $verified = $api->verifyPilotAccess($origin, $key);
        } catch (ConnectionException) {
            $this->message = 'Could not connect to the pilot address.';

            return;
        }
        if (! $verified) {
            $this->message = 'The pilot gateway did not accept this device key.';

            return;
        }
        if (! app(RideDevice::class)->write(['origin' => $origin, 'key' => $key], 'pilot')) {
            $this->message = 'Could not save the device key in secure storage.';

            return;
        }

        $this->back();
    }

    public function useUsb(): void
    {
        if (config('rides.pilot_enrollment') && app(RideDevice::class)->write([], 'pilot')) {
            $this->back();

            return;
        }
        $this->message = 'Could not switch to the USB pilot address.';
    }

    public function render(): View
    {
        return view('native.pilot-access', [
            'enabled' => (bool) config('rides.pilot_enrollment'),
            'message' => $this->message,
        ]);
    }
}
