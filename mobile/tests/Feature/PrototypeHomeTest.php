<?php

use App\NativeComponents\Home;
use App\Services\PrototypeGuidance;
use App\Services\PrototypeLocation;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Native\Mobile\Testing\Native;

test('the native start screen reports when the prototype API is missing', function () {
    config(['prototype.api_origin' => '']);

    Native::visit('/')
        ->assertSee("Riders' Locator")
        ->assertSee('This build needs a test API address.');
});

test('the observer can join a test run and clears its data on access loss', function () {
    $run = (string) Str::ulid();
    $token = str_repeat('a', 64);
    $now = now()->getTimestampMs();
    config(['prototype.api_origin' => 'https://riders.test']);
    Http::preventStrayRequests();
    $url = 'https://riders.test/api/v1/prototype/runs/'.$run.'/snapshot';
    Http::fake([$url => Http::sequence()
        ->push([
            'server_time' => $now,
            'expires_at' => $now + 600_000,
            'destination' => ['label' => 'Test checkpoint', 'latitude' => 25, 'longitude' => 121],
            'sharing' => false,
            'location' => null,
        ])
        ->push(['code' => 'invalid_credential'], 401)]);

    Native::test(Home::class)
        ->assertSee('Two-phone location test')
        ->set('runId', $run)
        ->set('participantToken', $token)
        ->tap('connect')
        ->assertSet('participantToken', '')
        ->assertSee('Test checkpoint')
        ->assertSee('Sharing off')
        ->firePoll('refresh')
        ->assertDontSee('Test checkpoint')
        ->assertSee('This test run is unavailable. Check the run ID and token.');

    Http::assertSent(fn (Request $request): bool => $request->url() === $url && $request->hasHeader('Authorization', 'Bearer '.$token));
});

test('the observer clears the sender location when sharing stops and keeps the destination', function () {
    $this->freezeSecond();
    $run = (string) Str::ulid();
    $now = now()->getTimestampMs();
    $stoppedSnapshot = [
        'server_time' => $now,
        'expires_at' => $now + 600_000,
        'destination' => ['label' => 'Test checkpoint', 'latitude' => 25, 'longitude' => 121],
        'sharing' => false,
        'location' => null,
    ];
    config(['prototype.api_origin' => 'https://riders.test']);
    Http::preventStrayRequests();
    Http::fake(['https://riders.test/api/v1/prototype/runs/'.$run.'/snapshot' => Http::sequence()
        ->push(array_replace($stoppedSnapshot, [
            'sharing' => true,
            'location' => [
                'latitude' => 25.04,
                'longitude' => 121.5654,
                'accuracy' => 10,
                'captured_at' => $now,
                'received_at' => $now,
                'expires_at' => $now + 300_000,
            ],
        ]))
        ->push($stoppedSnapshot)]);

    Native::visit('/')
        ->set('runId', $run)
        ->set('participantToken', str_repeat('a', 64))
        ->tap('connect')
        ->assertSee('25.04, 121.5654')
        ->firePoll('refresh')
        ->assertSee('Sharing off')
        ->assertSee('Test checkpoint')
        ->assertDontSee('25.04, 121.5654');
});

test('the Android sender can replace an old generation only after explicit start and permission', function () {
    $this->freezeSecond();
    $run = (string) Str::ulid();
    $generation = (string) Str::ulid();
    $participant = str_repeat('a', 64);
    $uploadToken = str_repeat('b', 64);
    $now = now()->subMinutes(39)->getTimestampMs();
    $origin = 'https://riders.test';
    $runUrl = $origin.'/api/v1/prototype/runs/'.strtoupper($run);
    $uploadPath = '/api/v1/rides/'.strtolower($run).'/location-beacon';
    config(['prototype.api_origin' => $origin]);
    Http::preventStrayRequests();
    Http::fake([
        $runUrl.'/snapshot' => Http::response([
            'server_time' => $now,
            'expires_at' => $now + 600_000,
            'destination' => null,
            'sharing' => true,
            'location' => null,
        ]),
        $runUrl.'/sharing' => Http::response([
            'generation' => $generation,
            'upload_endpoint' => $uploadPath,
            'upload_token' => $uploadToken,
            'expires_at' => $now + 600_000,
        ], 201),
    ]);

    $location = Mockery::mock(PrototypeLocation::class);
    $location->shouldReceive('available')->andReturn(true);
    $location->shouldReceive('prepare')->twice()->andReturn('permission_required', 'ready');
    $location->shouldReceive('start')->once()->withArgs(fn (array $session): bool => $session['generation'] === $generation
        && $session['uploadToken'] === $uploadToken
        && $session['uploadUrl'] === $origin.$uploadPath
        && $session['revokeToken'] === $participant
        && $session['revokeUrl'] === $runUrl.'/sharing?generation='.$generation
        && $session['serverTimeMs'] >= $now
        && $session['serverTimeMs'] < $now + 5_000
        && $session['durationMs'] > 0
        && $session['durationMs'] <= 600_000
    )->andReturn(true);
    $location->shouldReceive('state')->with($generation)->andReturn('active');
    $this->instance(PrototypeLocation::class, $location);

    $screen = Native::visit('/')
        ->set('runId', $run)
        ->set('participantToken', $participant)
        ->tap('connect')
        ->assertSee('Share from this device')
        ->tap('start-sharing')
        ->assertSee('Allow precise location, then tap Start sharing again.');

    Http::assertSentCount(1);
    $screen->tap('start-sharing')->assertSee('This tablet is sharing GPS.');
    Http::assertSent(fn (Request $request): bool => $request->method() === 'POST'
        && $request->url() === $runUrl.'/sharing'
        && $request->hasHeader('Authorization', 'Bearer '.$participant));
});

test('an offline observer hides an expired fix and retains the test destination', function () {
    $this->freezeSecond();
    $run = (string) Str::ulid();
    $now = now()->getTimestampMs();
    $destination = ['label' => 'Test checkpoint', 'latitude' => 25, 'longitude' => 121];
    config(['prototype.api_origin' => 'https://riders.test']);
    Http::preventStrayRequests();
    Http::fake(['https://riders.test/api/v1/prototype/runs/'.$run.'/snapshot' => Http::sequence()
        ->push([
            'server_time' => $now,
            'expires_at' => $now + 600_000,
            'destination' => $destination,
            'sharing' => true,
            'location' => [
                'latitude' => 25.04,
                'longitude' => 121.5654,
                'accuracy' => 10,
                'captured_at' => $now,
                'received_at' => $now,
                'expires_at' => $now + 300_000,
            ],
        ])->pushFailedConnection()]);

    $screen = Native::visit('/')
        ->set('runId', $run)
        ->set('participantToken', str_repeat('a', 64))
        ->tap('connect')
        ->assertSee('Live')
        ->assertSee('25.04, 121.5654');

    $this->travel(5)->minutes();
    $screen->firePoll('refresh')
        ->assertSee('Connection interrupted. Retrying shortly.')
        ->assertSee('Test checkpoint')
        ->assertSee('Location unavailable')
        ->assertDontSee('25.04, 121.5654');
});

test('directions opens the shared destination without starting location sharing', function () {
    $this->freezeSecond();
    $run = (string) Str::ulid();
    $now = now()->getTimestampMs();
    $destination = ['label' => 'Test checkpoint', 'latitude' => 25.04, 'longitude' => 121.5654];
    config(['prototype.api_origin' => 'https://riders.test']);
    Http::preventStrayRequests();
    Http::fake(['https://riders.test/api/v1/prototype/runs/'.$run.'/snapshot' => Http::response([
        'server_time' => $now,
        'expires_at' => $now + 600_000,
        'destination' => $destination,
        'sharing' => false,
        'location' => null,
    ])]);

    $guidance = Mockery::mock(PrototypeGuidance::class);
    $guidance->shouldReceive('available')->andReturn(true);
    $guidance->shouldReceive('open')->once()->withArgs(fn (array $target, int $remaining): bool => $target === $destination && $remaining > 0 && $remaining <= 600_000
    )->andReturn(false);
    $this->instance(PrototypeGuidance::class, $guidance);

    Native::visit('/')
        ->set('runId', $run)
        ->set('participantToken', str_repeat('a', 64))
        ->tap('connect')
        ->tap('open-guidance')
        ->assertSee('Guidance is unavailable on this build.')
        ->assertSee('Test checkpoint')
        ->assertSee('Sharing off');

    Http::assertSentCount(1);
});
