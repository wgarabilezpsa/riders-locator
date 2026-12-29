<?php

use App\Services\PrototypeLocation;
use App\Services\RideSnapshot;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Native\Mobile\Testing\FakeBridge;
use Native\Mobile\Testing\Native;

beforeEach(function () {
    config(['rides.api_origin' => 'https://private-rides.test', 'rides.pilot_enrollment' => false]);
    Http::preventStrayRequests();
});

test('private sharing is opt-in and a pending stop is reconciled without restarting GPS', function (string $role) {
    $origin = 'https://private-rides.test';
    $ride = (string) Str::ulid();
    $generation = (string) Str::ulid();
    $token = $role === 'leader' ? '31|'.Str::random(40) : str_repeat('a', 64);
    $pilotKey = str_repeat('c', 64);
    $upload = str_repeat('b', 64);
    $now = now()->getTimestampMs();
    $url = $origin.'/api/v1/rides/'.$ride;
    $snapshot = privateRideSnapshot($ride, $now);
    $member = $role === 'leader' ? 0 : 1;
    $snapshot['members'][$member]['sharing'] = false;
    $snapshot['members'][$member]['location'] = null;
    $snapshot['viewer'] = ['member_id' => $snapshot['members'][$member]['id'], 'generation' => null];
    $slots = [
        'pilot' => ['origin' => $origin, 'key' => $pilotKey],
        $role => ['origin' => $origin, 'ride_id' => $ride, $role.'_token' => $token],
    ];
    config(['rides.pilot_enrollment' => true]);
    FakeBridge::enable()
        ->respondTo('RidersLocation.ReadRide', function (array $params) use (&$slots): array {
            return isset($slots[$params['slot']]) ? ['value' => json_encode($slots[$params['slot']])] : ['status' => 'empty'];
        })
        ->respondTo('RidersLocation.WriteRide', function (array $params) use (&$slots): array {
            $slots[$params['slot']] = json_decode($params['value'], true);

            return ['success' => true];
        });
    $stops = 0;
    Http::fake(function (Request $request) use ($url, $token, $pilotKey, $upload, $generation, $now, &$stops, &$snapshot) {
        expect($request->hasHeader('Authorization', 'Bearer '.$token))->toBeTrue()
            ->and($request->hasHeader('X-Riders-Pilot-Key', $pilotKey))->toBeTrue();
        if ($request->url() === $url.'/snapshot') {
            return Http::response($snapshot);
        }
        if ($request->method() === 'POST') {
            expect($request->hasHeader('Idempotency-Key'))->toBeTrue();
            $snapshot['viewer']['generation'] = $generation;

            return Http::response([
                'generation' => $generation, 'upload_token' => $upload,
                'upload_endpoint' => parse_url($url, PHP_URL_PATH).'/location-beacon',
                'server_time' => $now, 'expires_at' => $now + 600_000,
            ], 201);
        }
        expect($request->url())->toBe($url.'/sharing?generation='.$generation);
        if (++$stops === 1) {
            return Http::failedConnection()($request);
        }
        $snapshot['viewer']['generation'] = null;

        return Http::response('', 204);
    });
    $location = Mockery::mock(PrototypeLocation::class);
    $location->shouldReceive('prepare')->twice()->andReturn('permission_required', 'ready');
    $location->shouldReceive('start')->once()->withArgs(fn (array $session) => $session['uploadToken'] === $upload
        && $session['revokeToken'] === $token && $session['pilotKey'] === $pilotKey
        && $session['uploadUrl'] === $url.'/location-beacon' && $session['revokeUrl'] === $url.'/sharing?generation='.$generation
    )->andReturnTrue();
    $location->shouldReceive('stop')->with($generation)->twice();
    $this->instance(PrototypeLocation::class, $location);
    $page = $role === 'leader' ? '/leader-rides' : '/private-ride';
    $screen = Native::visit($page)->assertSee('GPS sharing off')->tap('start-sharing')->assertSee('Allow precise location');
    Http::assertSentCount(1);
    $screen->tap('start-sharing')->assertSee('GPS sharing on')->tap('stop-sharing')->assertSee('Stop pending');
    expect($slots['sharing']['stop'])->toBeTrue()->and($slots['sharing'])->not->toHaveKey('upload_token');
    Native::visit($page)->assertSee('GPS sharing off');
    expect($slots['sharing'])->toBe([])->and($stops)->toBe(2);
})->with(['leader', 'member']);

test('a lost sharing response can be retried with the saved key after restart and explicit consent', function () {
    $origin = 'https://private-rides.test';
    $ride = (string) Str::ulid();
    $token = Str::random(64);
    $generation = (string) Str::ulid();
    $slots = ['member' => ['origin' => $origin, 'ride_id' => $ride, 'member_token' => $token]];
    FakeBridge::enable()
        ->respondTo('RidersLocation.ReadRide', function (array $params) use (&$slots): array {
            return isset($slots[$params['slot']]) ? ['value' => json_encode($slots[$params['slot']])] : ['status' => 'empty'];
        })
        ->respondTo('RidersLocation.WriteRide', function (array $params) use (&$slots): array {
            $slots[$params['slot']] = json_decode($params['value'], true);

            return ['success' => true];
        });
    $now = now()->getTimestampMs();
    $snapshot = privateRideSnapshot($ride, $now);
    $snapshot['viewer'] = ['member_id' => $snapshot['members'][1]['id'], 'generation' => $generation];
    $snapshot['members'][1]['sharing'] = true;
    $url = $origin.'/api/v1/rides/'.$ride;
    Http::fake([
        $url.'/snapshot' => Http::sequence()->push(privateRideSnapshot($ride, $now))->push($snapshot),
        $url.'/sharing' => Http::sequence()->pushFailedConnection()->push([
            'generation' => $generation, 'upload_token' => str_repeat('b', 64),
            'upload_endpoint' => parse_url($url, PHP_URL_PATH).'/location-beacon',
            'server_time' => $now, 'expires_at' => $now + 600_000,
        ], 201),
    ]);
    $location = Mockery::mock(PrototypeLocation::class);
    $location->shouldReceive('prepare')->twice()->andReturn('ready');
    $location->shouldReceive('start')->once()->andReturnTrue();
    $this->instance(PrototypeLocation::class, $location);

    Native::visit('/private-ride')->tap('start-sharing')->assertSee('Start pending');
    $key = $slots['sharing']['key'];
    $screen = Native::visit('/private-ride')->assertSee('Start pending')->assertSee('Stop sharing');
    Http::assertSentCount(3);
    $screen->tap('start-sharing')->assertSee('GPS sharing on')->assertDontSee('Start pending');
    expect($slots['sharing']['generation'])->toBe($generation);
    expect(Http::recorded(fn (Request $request) => $request->url() === $url.'/sharing'
        && $request->hasHeader('Idempotency-Key', $key)))->toHaveCount(2);
});

test('a delayed stop after restart leaves a newer generation visible and independently stoppable', function (string $role) {
    $origin = 'https://private-rides.test';
    $ride = (string) Str::ulid();
    $old = (string) Str::ulid();
    $new = (string) Str::ulid();
    $token = $role === 'leader' ? '31|'.Str::random(40) : Str::random(64);
    $slots = [
        $role => ['origin' => $origin, 'ride_id' => $ride, $role.'_token' => $token],
        'sharing' => [
            'origin' => $origin, 'ride_id' => $ride, 'account' => hash('sha256', $token),
            'generation' => $old, 'stop' => true,
        ],
    ];
    FakeBridge::enable()
        ->respondTo('RidersLocation.ReadRide', fn (array $params) => ['value' => json_encode($slots[$params['slot']])])
        ->respondTo('RidersLocation.WriteRide', function (array $params) use (&$slots): array {
            $slots[$params['slot']] = json_decode($params['value'], true);

            return ['success' => true];
        });
    $location = Mockery::mock(PrototypeLocation::class);
    $location->shouldReceive('stop')->once()->with($old);
    $location->shouldReceive('stop')->once()->with($new);
    $location->shouldNotReceive('start');
    $this->instance(PrototypeLocation::class, $location);

    $snapshot = privateRideSnapshot($ride, now()->getTimestampMs());
    $index = $role === 'leader' ? 0 : 1;
    $snapshot['members'][$index]['sharing'] = true;
    $snapshot['members'][$index]['location'] = $snapshot['members'][0]['location'];
    $snapshot['members'][$index]['location']['latitude'] = 24.75;
    $snapshot['viewer'] = ['member_id' => $snapshot['members'][$index]['id'], 'generation' => $new];
    $url = $origin.'/api/v1/rides/'.$ride;
    Http::fake([
        $url.'/sharing?generation='.$old => Http::response('', 204),
        $url.'/snapshot' => Http::response($snapshot),
        $url.'/sharing?generation='.$new => Http::response('', 204),
    ]);

    $screen = Native::visit($role === 'leader' ? '/leader-rides' : '/private-ride')
        ->assertSee('GPS sharing on')
        ->assertDontSee('Location sharing stopped.')
        ->assertSee('24.75, 121.56');
    expect($slots['sharing'])->toBe([]);
    Http::assertSentCount(2);
    $screen->tap('stop-sharing')->assertSee('GPS sharing off')->assertDontSee('24.75, 121.56');
    Http::assertSentCount(3);
})->with(['leader', 'member']);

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

test('device denial pauses room polling until enrollment recovery', function (string $role) {
    $api = json_decode(file_get_contents(base_path('../fixtures/ride-api-v1.json')), true, flags: JSON_THROW_ON_ERROR);
    $data = $api['snapshot']['response'];
    $ride = $data['ride']['id'];
    $origin = 'https://private-rides.test';
    config(['rides.pilot_enrollment' => true]);
    $slots = [
        'pilot' => ['origin' => $origin, 'key' => str_repeat('a', 64)],
        $role => ['origin' => $origin, 'ride_id' => $ride, $role.'_token' => $role === 'leader' ? '1|'.Str::random(40) : str_repeat('b', 64)],
    ];
    FakeBridge::enable()->respondTo('RidersLocation.ReadRide', function (array $params) use (&$slots): array {
        return isset($slots[$params['slot']]) ? ['value' => json_encode($slots[$params['slot']])] : ['status' => 'empty'];
    });
    if ($role === 'leader') {
        $data['viewer'] = ['role' => 'leader', 'member_id' => $data['members'][0]['id'], 'generation' => null];
    }
    $error = $api['errors']['device'];
    Http::fake([$origin.'/api/v1/rides/'.$ride.'/snapshot' => Http::sequence()
        ->push($error['response'], $error['status'])->push($data)]);
    $screen = Native::visit($role === 'leader' ? '/leader-rides' : '/private-ride')
        ->assertSee('Device access ended')->assertDontSee('Loop');
    $screen->firePoll($role === 'leader' ? 'pollRide' : 'refresh');
    Http::assertSentCount(1);
    $slots['pilot']['key'] = str_repeat('c', 64);
    $screen->tap('retry-ride')->assertSee('Loop')->assertSee('Riders (2/20)');
    Http::assertSentCount(2);
    Http::assertSent(fn (Request $request) => $request->hasHeader('X-Riders-Pilot-Key', $slots['pilot']['key']));
})->with(['leader', 'member']);

test('room capacity matches the roster and is independent of itinerary length', function () {
    $ride = (string) Str::ulid();
    $data = privateRideSnapshot($ride, now()->getTimestampMs());
    expect(RideSnapshot::fromResponse($data, $ride)->capacity)->toBe(20);
    while (count($data['members']) < 21) {
        $data['members'][] = ['id' => (string) Str::ulid()] + $data['members'][1];
    }
    expect(RideSnapshot::fromResponse($data, $ride))->toBeNull();
    $data['ride'] += ['capacity' => 50, 'remaining_places' => 29];
    foreach ($data['members'] as $member) {
        $data['pins'][] = ['id' => (string) Str::ulid(), 'member_id' => $member['id']] + $data['checkpoint'];
    }
    $snapshot = RideSnapshot::fromResponse($data, $ride);
    expect($snapshot->capacity)->toBe(50)->and($snapshot->remainingPlaces)->toBe(29);
    $data['stops'] = array_fill(0, 21, $data['checkpoint']);
    expect(RideSnapshot::fromResponse($data, $ride))->toBeNull();
    unset($data['stops']);
    $data['ride']['remaining_places'] = 30;
    expect(RideSnapshot::fromResponse($data, $ride))->toBeNull();
});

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

    config(['rides.api_origin' => '', 'rides.pilot_enrollment' => true]);
    Native::visit('/')->tap('private-rides')->assertNavigatedTo('/private-ride');
    Native::visit('/private-ride')->tap('wireless-setup')->assertNavigatedTo('/pilot-access');
});

test('a rider can share a fixed pin, rename it, navigate to it and remove it without publishing GPS', function () {
    $ride = (string) Str::ulid();
    $origin = 'https://private-rides.test';
    $token = Str::random(64);
    $record = ['origin' => $origin, 'ride_id' => $ride, 'member_token' => $token];
    $tick = 1000;
    $bridge = simulateRideDevice($record, $tick)
        ->respondTo('RidersLocation.MapCenter', ['latitude' => 24.75, 'longitude' => 121.5]);
    $snapshot = privateRideSnapshot($ride, now()->getTimestampMs());
    $snapshot['ride']['mode'] = 'motorcycle';
    $snapshot['checkpoint']['revision'] = 3;
    $member = $snapshot['members'][1]['id'];
    $snapshot['viewer'] = ['member_id' => $member, 'generation' => null];
    $pin = ['id' => (string) Str::ulid(), 'member_id' => $member, 'author' => 'Jules', 'revision' => 1,
        'label' => 'Cafe', 'latitude' => 24.75, 'longitude' => 121.5];
    $updated = ['label' => 'Bakery', 'revision' => 2] + $pin;
    $url = $origin.'/api/v1/rides/'.$ride;
    Http::fake([
        $url.'/snapshot' => Http::sequence()->push($snapshot)
            ->push($snapshot + ['pins' => [$pin]])->push($snapshot + ['pins' => [$updated]])->push($snapshot),
        $url.'/pin' => Http::response('', 204),
    ]);
    $bridge->respondTo('RidersLocation.OpenGuidance', fn (array $params) => ['success' => $params['label'] === 'Bakery']);
    $screen = Native::visit('/private-ride', platform: 'android')->tap('edit-pin')->set('pinLabel', 'Cafe')
        ->tap('pick-pin')->tap('save-pin')->assertSee('Cafe')->assertSee('Jules · 24.75, 121.5')
        ->assertDontSee('Set regroup point')->tap('edit-pin')->assertSet('pinLabel', 'Cafe')
        ->set('pinLabel', 'Bakery')->tap('save-pin')->assertSee('Bakery');
    $screen->tap('directions-'.$pin['id'])->assertDontSee('Guidance is unavailable')
        ->tap('regroup-directions')->assertSee('Guidance is unavailable')
        ->assertSee('North café')->tap('remove-pin-'.$pin['id'])->assertDontSee('Bakery');
    $bridge->assertCalled('RidersLocation.OpenGuidance', fn (array $params) => $params['mode'] === 'motorcycle'
        && $params['rideId'] === $ride && $params['origin'] === $origin && $params['token'] === $token
        && $params['label'] === 'Bakery' && $params['latitude'] === 24.75 && $params['longitude'] === 121.5
        && $params['remainingMs'] === 600_000 && $params['checkpointRevision'] === 3);
    $bridge->assertCalled('RidersLocation.OpenGuidance', fn (array $params) => $params['label'] === 'North café');
    Http::assertSent(fn (Request $request) => $request->method() === 'PUT' && $request->url() === $url.'/pin'
        && $request->data() === ['label' => 'Bakery', 'latitude' => 24.75, 'longitude' => 121.5]);
    Http::assertNotSent(fn (Request $request) => str_ends_with($request->url(), '/sharing'));
    $bridge->assertNotCalled('RidersLocation.Start');
});

test('a one-time device fix can be used for a pin without starting a sharing session', function () {
    $ride = (string) Str::ulid();
    $record = ['origin' => 'https://private-rides.test', 'ride_id' => $ride, 'member_token' => Str::random(64)];
    $tick = 1000;
    $bridge = simulateRideDevice($record, $tick)
        ->respondTo('RidersLocation.PinLocation', ['latitude' => 25.2, 'longitude' => 121.3]);
    Http::fake(['*/snapshot' => Http::response(privateRideSnapshot($ride, now()->getTimestampMs())), '*/pin' => Http::response('', 204)]);
    Native::visit('/private-ride')->tap('edit-pin')->set('pinLabel', 'Waiting here')
        ->tap('pin-location')->assertSee('Location captured')->tap('save-pin')->assertSee('GPS sharing off');
    Http::assertSent(fn (Request $request) => $request->method() === 'PUT'
        && $request->data() === ['label' => 'Waiting here', 'latitude' => 25.2, 'longitude' => 121.3]);
    $bridge->assertNotCalled('RidersLocation.Start');
});

test('riders see the ordered plan in the lobby and the current checkpoint on the active map', function () {
    $ride = (string) Str::ulid();
    $record = ['origin' => 'https://private-rides.test', 'ride_id' => $ride, 'member_token' => Str::random(64)];
    $tick = 1000;
    simulateRideDevice($record, $tick);
    $lobby = privateRideSnapshot($ride, now()->getTimestampMs());
    $lobby['ride']['status'] = 'lobby';
    $lobby['stops'] = [
        $lobby['checkpoint'],
        ['label' => 'City Hall', 'latitude' => 25.03, 'longitude' => 121.56],
        ['label' => 'Station', 'latitude' => 25.05, 'longitude' => 121.57],
    ];
    $active = $lobby;
    $active['ride']['status'] = 'active';
    $active['checkpoint'] = $active['stops'][1];
    $active['current_stop'] = 1;
    Http::fake(['*/snapshot' => Http::sequence()->push($lobby)->push($active)]);

    Native::visit('/private-ride')->assertSee('First stop')->assertSee('City Hall')->assertSee('Station')
        ->assertDontSee('Advance to this stop')->assertMissingElement('ride_map');
    Native::visit('/private-ride')->assertSee('Current regroup point')->assertSee('Next stop')->assertElement('ride_map');
    $snapshot = RideSnapshot::fromResponse($active, $ride);
    expect(array_column($snapshot->mapPoints([]), 'kind'))->toBe(['stop-1', 'checkpoint', 'stop-3']);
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
