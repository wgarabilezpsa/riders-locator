<?php

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Native\Mobile\Testing\FakeBridge;
use Native\Mobile\Testing\Native;

beforeEach(function () {
    config(['rides.api_origin' => 'https://private-rides.test']);
    Http::preventStrayRequests();
});

function simulateRideDevice(array &$record, int &$tick): FakeBridge
{
    return FakeBridge::enable()
        ->respondTo('RidersLocation.ReadRide', function () use (&$record): array {
            return $record === [] ? ['status' => 'empty'] : ['value' => json_encode($record)];
        })
        ->respondTo('RidersLocation.WriteRide', function (array $parameters) use (&$record): array {
            $record = json_decode($parameters['value'], true);

            return ['success' => true];
        })
        ->respondTo('RidersLocation.ElapsedTime', function () use (&$tick): array {
            return ['milliseconds' => $tick];
        });
}

function privateRideSnapshot(string $ride, int $now): array
{
    return [
        'server_time' => $now,
        'ride' => ['id' => $ride, 'title' => 'Sunday loop', 'status' => 'active', 'expires_at' => $now + 600_000],
        'checkpoint' => ['label' => 'North café', 'latitude' => 25, 'longitude' => 121],
        'members' => [
            [
                'id' => (string) Str::ulid(),
                'display_name' => 'Mina',
                'role' => 'leader',
                'sharing' => true,
                'location' => [
                    'latitude' => 25.04,
                    'longitude' => 121.56,
                    'accuracy' => 125,
                    'captured_at' => $now,
                    'received_at' => $now + 1000,
                    'expires_at' => $now + 300_000,
                ],
            ],
            ['id' => (string) Str::ulid(), 'display_name' => 'Jules', 'role' => 'rider', 'sharing' => false, 'location' => null],
        ],
    ];
}

test('private rides are available from the prototype home when an HTTPS ride API is configured', function () {
    Native::visit('/')
        ->assertSee('Two-phone location test')
        ->tap('private-rides')
        ->assertNavigatedTo('/private-ride');

    config(['rides.api_origin' => 'http://private-rides.test']);
    Native::visit('/')->assertSee('Two-phone location test')->assertDontSee('Private rides');
});

test('a lost join response is replayed after restart and the next launch uses the saved member token', function () {
    $record = [];
    $tick = 1000;
    simulateRideDevice($record, $tick);
    $ride = (string) Str::ulid();
    $token = Str::random(64);
    $attempts = [];
    $snapshot = privateRideSnapshot($ride, now()->getTimestampMs());
    Http::fake(function (Request $request) use (&$attempts, &$record, $ride, $token, $snapshot) {
        if ($request->url() === 'https://private-rides.test/api/v1/ride-invites/redeem') {
            expect($request->data())->toBe(['code' => '01234567', 'display_name' => 'Jules'])
                ->and($request->hasHeader('Idempotency-Key', $record['key']))->toBeTrue();
            $attempts[] = $request->header('Idempotency-Key');

            return count($attempts) === 1
                ? Http::failedConnection()($request)
                : Http::response(['ride_id' => $ride, 'member_token' => $token], 201);
        }

        expect($request->url())->toBe("https://private-rides.test/api/v1/rides/{$ride}/snapshot")
            ->and($request->hasHeader('Authorization', 'Bearer '.$token))->toBeTrue();

        return Http::response($snapshot);
    });

    Native::visit('/private-ride')
        ->set('rideCode', '01234567')
        ->set('displayName', 'Jules')
        ->tap('join-ride')
        ->assertSet('rideCode', '')
        ->assertSee('Retry join');

    Native::visit('/private-ride')
        ->assertSee('Retry join')
        ->tap('retry-ride')
        ->assertSee('Sunday loop')
        ->assertSee('North café')
        ->assertSee('Mina · Leader')
        ->assertSee('Jules')
        ->assertSee('Sharing off');

    expect($attempts)->toHaveCount(2)
        ->and($attempts[1])->toBe($attempts[0])
        ->and($record)->toBe(['origin' => 'https://private-rides.test', 'ride_id' => $ride, 'member_token' => $token]);

    Native::visit('/private-ride')->assertSee('Sunday loop');
    expect($attempts)->toHaveCount(2);
});

test('the app never submits a join when secure persistence fails', function () {
    $record = [];
    $tick = 1000;
    simulateRideDevice($record, $tick)->respondTo('RidersLocation.WriteRide', ['success' => false]);
    Http::fake();

    Native::visit('/private-ride')
        ->set('rideCode', '01234567')
        ->set('displayName', 'Jules')
        ->tap('join-ride')
        ->assertSee('Could not update secure ride storage.');

    Http::assertNothingSent();
});

test('joining requires eight digits before a request is sent', function () {
    $record = [];
    $tick = 1000;
    simulateRideDevice($record, $tick);
    Http::fake();

    Native::visit('/private-ride')
        ->set('rideCode', '1234567A')
        ->set('displayName', 'Jules')
        ->tap('join-ride')
        ->assertSee('Enter an eight-digit ride code');

    Http::assertNothingSent();
});

test('a retained roster ages live locations offline and clears the room at cutoff', function () {
    $ride = (string) Str::ulid();
    $record = ['origin' => 'https://private-rides.test', 'ride_id' => $ride, 'member_token' => Str::random(64)];
    $tick = 1000;
    simulateRideDevice($record, $tick);
    Http::fake([
        "https://private-rides.test/api/v1/rides/{$ride}/snapshot" => Http::sequence()
            ->push(privateRideSnapshot($ride, now()->getTimestampMs()))
            ->pushFailedConnection()
            ->pushFailedConnection(),
    ]);

    $screen = Native::visit('/private-ride')->assertSee('Live')->assertSee('Approximate · 25.04, 121.56')
        ->assertElement('ride_map', fn (array $node): bool => count(json_decode($node['props']['points'], true)) === 2);

    $tick += 21_000;
    $screen->firePoll('refresh')->assertSee('Last seen')->assertSee('The ride may be out of date.');

    $tick += 280_000;
    $screen->firePoll('refresh')
        ->assertDontSee('25.04, 121.56')
        ->assertElement('ride_map', fn (array $node): bool => array_column(json_decode($node['props']['points'], true), 'kind') === ['checkpoint'])
        ->assertSee('Mina · Leader')
        ->assertSee('Location unavailable')
        ->assertSee('North café');

    $tick += 300_000;
    $screen->firePoll('refresh')->assertDontSee('Mina')->assertDontSee('North café')->assertSee('This ride has expired.');
    expect($record)->toBe([]);
});

test('a member sees the regroup map when the leader moves the ride out of the lobby', function () {
    $ride = (string) Str::ulid();
    $record = ['origin' => 'https://private-rides.test', 'ride_id' => $ride, 'member_token' => Str::random(64)];
    $tick = 1000;
    simulateRideDevice($record, $tick);
    $active = privateRideSnapshot($ride, now()->getTimestampMs());
    $active['pins'] = [['id' => (string) Str::ulid(), 'label' => 'Coffee stop', 'latitude' => 25.01, 'longitude' => 121.01]];
    $lobby = array_replace($active, ['ride' => array_replace($active['ride'], ['status' => 'lobby'])]);
    Http::fake(['https://private-rides.test/api/v1/rides/'.$ride.'/snapshot' => Http::sequence()->push($lobby)->push($active)]);

    $screen = Native::visit('/private-ride')->assertSee('Lobby')->assertMissingElement('ride_map');
    $tick += 5000;
    $screen->firePoll('refresh')
        ->assertSee('Active ride')
        ->assertElement('column', fn (array $node): bool => count($node['children'] ?? []) === 2
            && in_array(1024, array_column(json_decode($node['props']['_variants'] ?? '[]', true), 'min'), true))
        ->assertElement('ride_map', function (array $node): bool {
            $points = json_decode($node['props']['points'], true);

            return array_column($points, 'kind') === ['checkpoint', 'leader', 'pin'];
        });
});

test('an offline launch offers a retry and confirmed access loss clears the saved membership', function () {
    $ride = (string) Str::ulid();
    $record = ['origin' => 'https://private-rides.test', 'ride_id' => $ride, 'member_token' => Str::random(64)];
    $tick = 1000;
    simulateRideDevice($record, $tick);
    Http::fake([
        "https://private-rides.test/api/v1/rides/{$ride}/snapshot" => Http::sequence()
            ->pushFailedConnection()
            ->push(['code' => 'membership_revoked'], 403),
    ]);

    Native::visit('/private-ride')
        ->assertSee('Connection interrupted.')
        ->assertDontSee('Join ride')
        ->tap('retry-ride')
        ->assertSee('You no longer have access to this ride.')
        ->assertSee('Join ride');

    expect($record)->toBe([]);
});

test('snapshot throttling applies to automatic polls and manual retries', function () {
    $ride = (string) Str::ulid();
    $record = ['origin' => 'https://private-rides.test', 'ride_id' => $ride, 'member_token' => Str::random(64)];
    $tick = 1000;
    simulateRideDevice($record, $tick);
    Http::fake([
        "https://private-rides.test/api/v1/rides/{$ride}/snapshot" => Http::sequence()
            ->push([], 429, ['Retry-After' => '15'])
            ->push(privateRideSnapshot($ride, now()->getTimestampMs())),
    ]);

    $screen = Native::visit('/private-ride')->assertSee('The ride service is busy.');
    $tick += 14_000;
    $screen->firePoll('refresh')->tap('retry-ride')->assertDontSee('Sunday loop');
    Http::assertSentCount(1);

    $tick += 1000;
    $screen->firePoll('refresh')->assertSee('Sunday loop');
    Http::assertSentCount(2);
});

test('leaving submits the saved membership only after confirmation and clears the local room', function () {
    $ride = (string) Str::ulid();
    $token = Str::random(64);
    $record = ['origin' => 'https://private-rides.test', 'ride_id' => $ride, 'member_token' => $token];
    $tick = 1000;
    simulateRideDevice($record, $tick);
    $url = "https://private-rides.test/api/v1/rides/{$ride}/membership";
    Http::fake([
        "https://private-rides.test/api/v1/rides/{$ride}/snapshot" => Http::response(privateRideSnapshot($ride, now()->getTimestampMs())),
        $url => Http::response('', 204),
    ]);

    $screen = Native::visit('/private-ride')->tap('leave-ride')->assertSee('Leave this ride?');
    Http::assertSentCount(1);

    $screen->tap('confirm-leave')->assertSee('You left the ride.')->assertDontSee('North café');

    Http::assertSent(fn (Request $request): bool => $request->url() === $url
        && $request->method() === 'DELETE' && $request->hasHeader('Authorization', 'Bearer '.$token));
    expect($record)->toBe([]);
});
