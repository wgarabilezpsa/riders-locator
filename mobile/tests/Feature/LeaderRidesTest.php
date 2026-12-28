<?php

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Native\Mobile\Testing\FakeBridge;
use Native\Mobile\Testing\Native;

beforeEach(function () {
    config(['rides.pilot_enrollment' => false]);
});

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
        ->respondTo('RidersLocation.CopyInvite', ['success' => true])
        ->respondTo('RidersLocation.SearchPlaces', ['results' => json_encode([
            ['address' => 'North Road', 'latitude' => 25, 'longitude' => 121],
        ])])
        ->respondTo('RidersLocation.MapCenter', ['latitude' => 25.1, 'longitude' => 121]);

    Native::visit('/private-ride')->tap('leader-rides')->assertNavigatedTo('/leader-rides');
    $screen = Native::visit('/leader-rides')
        ->set('email', 'lead@example.test')
        ->set('password', 'test-password')
        ->tap('leader-login')
        ->assertSet('password', '')
        ->set('title', 'Sunday loop')
        ->set('displayName', 'Mina')
        ->set('place', 'Trailhead')
        ->tap('search-places')
        ->tap('result-0')
        ->assertElement('ride_map')
        ->tap('add-stop')
        ->set('place', 'Cafe')
        ->tap('choose-map')
        ->tap('add-stop')
        ->tap('up-1')
        ->assertSee('First stop')
        ->tap('leader-create')
        ->assertSee('Sunday loop')
        ->assertSee('Trailhead')
        ->assertMissingElement('ride_map')
        ->assertSee($code)
        ->tap('copy-code')->assertSee('Ride code copied.')
        ->tap('remove-'.$rider)->assertSee('Remove this rider and revoke the current code?');
    Http::assertNotSent(fn (Request $request): bool => $request->method() === 'DELETE');
    Http::assertSent(fn (Request $request): bool => $request->url() === $origin.'/api/v1/rides'
        && $request->method() === 'POST' && array_column($request->data()['stops'], 'label') === ['Cafe', 'Trailhead']
        && $request->data()['stops'][1]['latitude'] === 25.1 && $request->data()['stops'][1]['address'] === null);

    $screen->tap('confirm-ride-change')->assertSee('Rider removed and ride code revoked.')->assertDontSee($code)->assertDontSee('Jun');
    $bridge->assertCalled('RidersLocation.CopyInvite', fn (array $payload): bool => $payload['code'] === $code);
    Http::assertSent(fn (Request $request): bool => $request->method() === 'DELETE'
        && $request->url() === $origin.'/api/v1/rides/'.$ride.'/members/'.$rider
        && $request->hasHeader('Authorization', 'Bearer '.$token));
    expect($record)->toBe(['origin' => $origin, 'leader_token' => $token, 'ride_id' => $ride]);

    $screen->tap('start-ride')->assertSee('Active ride')->assertElement('ride_map');
});

test('a stale regroup selection refreshes the itinerary and requires a new choice', function () {
    $origin = 'https://private-rides.test';
    $ride = (string) Str::ulid();
    $token = '31|'.Str::random(40);
    $now = now()->getTimestampMs();
    $stops = [
        ['label' => 'Station', 'latitude' => 25, 'longitude' => 121],
        ['label' => 'Park', 'latitude' => 25.1, 'longitude' => 121.1],
        ['label' => 'Hill', 'latitude' => 25.2, 'longitude' => 121.2],
    ];
    $snapshot = [
        'server_time' => $now,
        'ride' => ['id' => $ride, 'title' => 'Sunday loop', 'status' => 'active', 'expires_at' => $now + 600_000],
        'members' => [], 'stops' => $stops,
    ];
    $url = $origin.'/api/v1/rides/'.$ride;
    config(['rides.api_origin' => $origin]);
    FakeBridge::enable()->respondTo('RidersLocation.ReadRide', ['value' => json_encode([
        'origin' => $origin, 'ride_id' => $ride, 'leader_token' => $token,
    ])]);
    Http::fake([
        $url.'/snapshot' => Http::sequence()
            ->push($snapshot + ['current_stop' => 0, 'checkpoint' => $stops[0] + ['revision' => 1]])
            ->push($snapshot + ['current_stop' => 2, 'checkpoint' => $stops[2] + ['revision' => 2]])
            ->push($snapshot + ['current_stop' => 1, 'checkpoint' => $stops[1] + ['revision' => 3]]),
        $url.'/checkpoint' => Http::sequence()->push(['code' => 'itinerary_changed'], 409)->pushStatus(204),
    ]);

    $screen = Native::visit('/leader-rides')->tap('select-stop-1')
        ->assertSee('The itinerary changed.')
        ->assertElement('ride_map', fn (array $node) => json_decode($node['props']['points'], true)[2]['kind'] === 'checkpoint');
    Http::assertSentCount(3);
    $screen->tap('select-stop-1')->assertDontSee('The itinerary changed.')
        ->assertElement('ride_map', fn (array $node) => json_decode($node['props']['points'], true)[1]['kind'] === 'checkpoint');
    Http::assertSentCount(5);
    Http::assertSent(fn (Request $request) => $request->url() === $url.'/checkpoint'
        && $request->data() === ['index' => 1, 'revision' => 2]);
});

test('a leader can promote a member pin without replacing an itinerary stop', function () {
    $origin = 'https://private-rides.test';
    $ride = (string) Str::ulid();
    $token = '31|'.Str::random(40);
    $now = now()->getTimestampMs();
    $pin = ['id' => (string) Str::ulid(), 'member_id' => (string) Str::ulid(), 'author' => 'Jun',
        'label' => 'Bakery', 'latitude' => 25.1, 'longitude' => 121.1, 'revision' => 4];
    $stop = ['label' => 'Station', 'latitude' => 25, 'longitude' => 121];
    $snapshot = [
        'server_time' => $now,
        'ride' => ['id' => $ride, 'title' => 'Sunday loop', 'status' => 'active', 'expires_at' => $now + 600_000],
        'members' => [], 'stops' => [$stop],
    ];
    $url = $origin.'/api/v1/rides/'.$ride;
    config(['rides.api_origin' => $origin]);
    FakeBridge::enable()->respondTo('RidersLocation.ReadRide', ['value' => json_encode([
        'origin' => $origin, 'ride_id' => $ride, 'leader_token' => $token,
    ])]);
    Http::fake([
        $url.'/snapshot' => Http::sequence()
            ->push($snapshot + ['pins' => [$pin], 'current_stop' => 0, 'checkpoint' => $stop + ['revision' => 1]])
            ->push($snapshot + ['pins' => [], 'current_stop' => null, 'checkpoint' => ['revision' => 2] + $pin]),
        $url.'/checkpoint' => Http::response('', 204),
    ]);
    Native::visit('/leader-rides')->tap('promote-'.$pin['id'])
        ->assertSee('Bakery')->assertSee('Station')->assertDontSee('Remove pin')
        ->assertElement('ride_map', function (array $node): bool {
            $points = json_decode($node['props']['points'], true);

            return array_column($points, 'kind') === ['checkpoint', 'stop-1'] && $points[0]['label'] === 'Bakery';
        });
    Http::assertSent(fn (Request $request) => $request->url() === $url.'/checkpoint'
        && $request->data() === ['pin_id' => $pin['id'], 'pin_revision' => 4, 'revision' => 1]);
});
