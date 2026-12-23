<?php

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Native\Mobile\Testing\FakeBridge;
use Native\Mobile\Testing\Native;

test('an Android leader can sign in, create a ride, copy its invite, and remove a rider', function () {
    $origin = 'https://private-rides.test';
    $ride = (string) Str::ulid();
    $rider = (string) Str::ulid();
    $code = '01234567';
    $token = '31|'.Str::random(40);
    $now = now()->getTimestampMs();
    $snapshot = [
        'server_time' => $now,
        'ride' => ['id' => $ride, 'title' => 'Sunday loop', 'status' => 'lobby', 'expires_at' => $now + 600_000],
        'checkpoint' => ['label' => 'Trailhead', 'latitude' => 25, 'longitude' => 121],
        'invite_active' => true,
        'members' => [
            ['id' => $rider, 'display_name' => 'Jun', 'role' => 'rider', 'sharing' => false],
        ],
    ];
    $record = [];
    config(['rides.api_origin' => $origin]);
    Http::preventStrayRequests();
    Http::fake([
        $origin.'/api/v1/leader/login' => Http::response(['leader_token' => $token]),
        $origin.'/api/v1/rides' => Http::sequence()->push(['rides' => []])->push(['ride_id' => $ride, 'code' => $code], 201),
        $origin.'/api/v1/rides/'.$ride.'/snapshot' => Http::sequence()
            ->push($snapshot)
            ->push(array_replace($snapshot, ['members' => [], 'invite_active' => false]))
            ->push(array_replace($snapshot, [
                'ride' => array_replace($snapshot['ride'], ['status' => 'active']),
                'members' => [], 'invite_active' => false,
            ])),
        $origin.'/api/v1/rides/'.$ride.'/members/'.$rider => Http::response('', 204),
        $origin.'/api/v1/rides/'.$ride.'/start' => Http::response('', 204),
    ]);
    $bridge = FakeBridge::enable()
        ->respondTo('RidersLocation.ReadRide', ['status' => 'empty'])
        ->respondTo('RidersLocation.WriteRide', function (array $parameters) use (&$record): array {
            expect($parameters['slot'])->toBe('leader');
            $record = json_decode($parameters['value'], true);

            return ['success' => true];
        })
        ->respondTo('RidersLocation.CopyInvite', ['success' => true]);

    Native::visit('/private-ride')->tap('leader-rides')->assertNavigatedTo('/leader-rides');
    $screen = Native::visit('/leader-rides')
        ->set('email', 'lead@example.test')
        ->set('password', 'test-password')
        ->tap('leader-login')
        ->assertSet('password', '')
        ->set('title', 'Sunday loop')
        ->set('displayName', 'Mina')
        ->set('checkpoint', 'Trailhead')
        ->set('latitude', '25')
        ->set('longitude', '121')
        ->tap('leader-create')
        ->assertSee('Sunday loop')
        ->assertSee('Trailhead')
        ->assertMissingElement('ride_map')
        ->assertSee($code)
        ->tap('copy-code')->assertSee('Ride code copied.')
        ->tap('remove-'.$rider)->assertSee('Remove this rider and revoke the current code?');
    Http::assertNotSent(fn (Request $request): bool => $request->method() === 'DELETE');

    $screen->tap('confirm-ride-change')->assertSee('Rider removed and ride code revoked.')->assertDontSee($code)->assertDontSee('Jun');
    $bridge->assertCalled('RidersLocation.CopyInvite', fn (array $payload): bool => $payload['code'] === $code);
    Http::assertSent(fn (Request $request): bool => $request->method() === 'DELETE'
        && $request->url() === $origin.'/api/v1/rides/'.$ride.'/members/'.$rider
        && $request->hasHeader('Authorization', 'Bearer '.$token));
    expect($record)->toBe(['origin' => $origin, 'leader_token' => $token, 'ride_id' => $ride]);

    $screen->tap('start-ride')->assertSee('Active ride')->assertElement('ride_map');
});
