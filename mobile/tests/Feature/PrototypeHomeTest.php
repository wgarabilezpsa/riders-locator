<?php

use App\NativeComponents\Home;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Native\Mobile\Testing\Native;

test('the native start screen reports when the prototype API is missing', function () {
    config(['prototype.api_origin' => '']);

    Native::visit('/')
        ->assertSee('SDD Riders Locator')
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
