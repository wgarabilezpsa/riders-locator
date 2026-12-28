<?php

use App\Services\RideApi;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Native\Mobile\Testing\FakeBridge;
use Native\Mobile\Testing\Native;

test('wireless enrollment consumes the numeric code and keeps only the device credential for ride requests', function () {
    $origin = 'https://wireless-pilot.test';
    $code = '012345678901';
    $record = [];
    config(['rides.api_origin' => 'https://127.0.0.1:8444', 'rides.pilot_enrollment' => true]);
    Http::preventStrayRequests();
    $ride = (string) Str::ulid();
    $member = Str::random(64);
    Http::fake([
        $origin.'/api/v1/pilot-access' => Http::sequence()
            ->push('', 204, ['X-Riders-Pilot-Access' => 'ok'])
            ->push('', 204, ['X-Riders-Pilot-Access' => 'ok'])
            ->push(['code' => 'pilot_key_used'], 409),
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
        ->set('address', $origin)->set('deviceKey', $code)->tap('pilot-connect')->assertSet('deviceKey', '');
    $key = $record['key'];
    expect($key)->toMatch('/\A[a-f0-9]{64}\z/');
    expect($record)->toBe(['origin' => $origin, 'key' => $key]);

    app(RideApi::class)->snapshot($ride, $member);
    Http::assertSent(fn (Request $request): bool => $request->url() === $origin.'/api/v1/pilot-access'
        && $request->method() === 'POST' && $request->hasHeader('X-Riders-Enrollment-Code', $code)
        && $request->hasHeader('X-Riders-Pilot-Key', $key) && ! $request->hasHeader('Authorization'));
    Http::assertSent(fn (Request $request): bool => $request->url() === $origin.'/api/v1/rides/'.$ride.'/snapshot'
        && ! $request->hasHeader('X-Riders-Enrollment-Code')
        && $request->hasHeader('X-Riders-Pilot-Key', $key) && $request->hasHeader('Authorization', 'Bearer '.$member));

    Native::visit('/pilot-access')->tap('pilot-usb');
    app(RideApi::class)->snapshot($ride, $member);
    Http::assertSent(fn (Request $request): bool => str_starts_with($request->url(), 'https://127.0.0.1:8444/')
        && ! $request->hasHeader('X-Riders-Pilot-Key'));

    Native::visit('/pilot-access')->set('address', $origin)->tap('pilot-connect');
    Http::assertSent(fn (Request $request): bool => $request->url() === $origin.'/api/v1/pilot-access'
        && $request->method() === 'GET' && $request->hasHeader('X-Riders-Pilot-Key', $key));
    Native::visit('/pilot-access')->set('deviceKey', $code)->tap('pilot-connect')->assertSee('already been used');
    expect($record)->toBe(['origin' => $origin, 'key' => $key]);
});

test('an interrupted enrollment can recover after restart with the original device credential', function (bool $repeatCode) {
    $origin = 'https://wireless-pilot.test';
    $record = [];
    config(['rides.pilot_enrollment' => true]);
    Http::preventStrayRequests();
    $responses = Http::sequence()->pushFailedConnection();
    if ($repeatCode) {
        $responses->push(['code' => 'device_already_enrolled'], 409);
    }
    Http::fake([$origin.'/api/v1/pilot-access' => $responses->push('', 204, ['X-Riders-Pilot-Access' => 'ok'])]);
    FakeBridge::enable()
        ->respondTo('RidersLocation.ReadRide', function () use (&$record): array {
            return ['value' => json_encode($record)];
        })
        ->respondTo('RidersLocation.WriteRide', function (array $params) use (&$record): array {
            $record = json_decode($params['value'], true);

            return ['success' => true];
        });

    Native::visit('/pilot-access')->set('address', $origin)->set('deviceKey', '123456789012')
        ->tap('pilot-connect')->assertSee('Connection interrupted');
    $key = $record['pending']['key'];
    $screen = Native::visit('/pilot-access');
    if ($repeatCode) {
        $screen->set('deviceKey', '123456789012')->tap('pilot-connect')->assertSee('Leave the key blank');
        expect($record['pending']['key'])->toBe($key);
    }
    $screen->tap('pilot-connect');
    expect($record)->toBe(['origin' => $origin, 'key' => $key]);
    Http::assertSent(fn (Request $request): bool => $request->method() === 'GET'
        && $request->hasHeader('X-Riders-Pilot-Key', $key) && ! $request->hasHeader('X-Riders-Enrollment-Code'));
})->with([false, true]);
