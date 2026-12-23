<?php

use App\Services\RideApi;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Native\Mobile\Testing\FakeBridge;
use Native\Mobile\Testing\Native;

test('wireless enrollment verifies the device key before attaching it to ride API requests', function () {
    $origin = 'https://wireless-pilot.test';
    $key = bin2hex(random_bytes(32));
    $record = [];
    config(['rides.api_origin' => 'https://127.0.0.1:8444', 'rides.pilot_enrollment' => true]);
    Http::preventStrayRequests();
    $ride = (string) Str::ulid();
    $member = Str::random(64);
    Http::fake([
        $origin.'/api/v1/pilot-access' => Http::response('', 204, ['X-Riders-Pilot-Access' => 'ok']),
        $origin.'/api/v1/rides/'.$ride.'/snapshot' => Http::response([]),
        'https://127.0.0.1:8444/*' => Http::response([]),
    ]);
    FakeBridge::enable()
        ->respondTo('RidersLocation.ReadRide', function (array $params) use (&$record): array {
            expect($params['slot'])->toBe('pilot');

            return $record === [] ? ['status' => 'empty'] : ['value' => json_encode($record)];
        })
        ->respondTo('RidersLocation.WriteRide', function (array $params) use (&$record): array {
            expect($params['slot'])->toBe('pilot');
            $record = json_decode($params['value'], true);

            return ['success' => true];
        });

    Native::visit('/pilot-access')
        ->set('address', $origin)->set('deviceKey', $key)->tap('pilot-connect')->assertSet('deviceKey', '');
    expect($record)->toBe(['origin' => $origin, 'key' => $key]);

    app(RideApi::class)->snapshot($ride, $member);
    Http::assertSent(fn (Request $request): bool => $request->url() === $origin.'/api/v1/pilot-access'
        && $request->hasHeader('X-Riders-Pilot-Key', $key) && ! $request->hasHeader('Authorization'));
    Http::assertSent(fn (Request $request): bool => $request->url() === $origin.'/api/v1/rides/'.$ride.'/snapshot'
        && $request->hasHeader('X-Riders-Pilot-Key', $key) && $request->hasHeader('Authorization', 'Bearer '.$member));

    Native::visit('/pilot-access')->tap('pilot-usb');
    app(RideApi::class)->snapshot($ride, $member);
    Http::assertSent(fn (Request $request): bool => str_starts_with($request->url(), 'https://127.0.0.1:8444/')
        && ! $request->hasHeader('X-Riders-Pilot-Key'));
});
