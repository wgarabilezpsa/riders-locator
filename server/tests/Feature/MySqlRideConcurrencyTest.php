<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\PrivateRides;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class MySqlRideConcurrencyTest extends TestCase
{
    // Workers need to see committed fixtures from the parent connection.
    use DatabaseTruncation;

    public function test_in_flight_beacons_cannot_restore_a_location_after_access_ends(): void
    {
        config(['rides.enabled' => true]);
        $rides = app(PrivateRides::class);
        $owner = User::factory()->create(['can_lead_rides' => true]);
        $leader = $owner->createToken('android-rides', ['ride-leader'], now()->addHour())->plainTextToken;
        $worker = <<<'PHP'
            require 'vendor/autoload.php';
            $app = require 'bootstrap/app.php';
            $kernel = $app->make(\Illuminate\Contracts\Http\Kernel::class);
            $kernel->bootstrap();
            \Tests\TestDatabase::verify($app);
            $session = json_decode(stream_get_contents(STDIN), true, flags: JSON_THROW_ON_ERROR);
            $request = \Illuminate\Http\Request::create($session['upload_endpoint'], 'POST', [], [], [], [
                'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json',
                'HTTP_AUTHORIZATION' => 'Bearer '.$session['upload_token'],
            ], json_encode(['latitude' => 0, 'longitude' => 0, 'accuracy' => 5, 'timestamp' => now()->getTimestampMs()]));
            \Illuminate\Support\Facades\DB::connection()->beforeExecuting(function ($sql) {
                if (str_contains($sql, 'from `rides`') && str_contains($sql, 'for update')) {
                    echo "locking\n";
                }
            });
            echo $kernel->handle($request)->getStatusCode();
            PHP;

        foreach (['stop', 'leave', 'remove', 'end', 'expiry'] as $action) {
            $room = $rides->create($owner, [
                'title' => 'Race', 'display_name' => 'Leader', 'mode' => 'motorcycle',
                'checkpoint' => ['label' => 'Start', 'latitude' => 0, 'longitude' => 0],
            ]);
            $id = $room['ride_id'];
            $url = '/api/v1/rides/'.$id;
            $member = $rides->join($room['code'], 'Rider', Str::random(48));
            $rides->start($owner, $id);
            $this->withToken($member['member_token']);
            $session = $this->postJson($url.'/sharing', [], ['Idempotency-Key' => Str::random(48)])->assertCreated()->json();
            $fix = ['latitude' => 0, 'longitude' => 0, 'accuracy' => 5, 'timestamp' => now()->getTimestampMs()];
            $this->withToken($session['upload_token'])->postJson($session['upload_endpoint'], $fix)->assertNoContent();
            $process = new Process([PHP_BINARY, '-r', $worker], base_path(), [
                'APP_ENV' => 'testing', 'APP_KEY' => config('app.key'), 'RIDERS_RIDE_ENABLED' => 'true',
                'RIDERS_PILOT_REQUIRED' => 'false', 'CACHE_STORE' => 'array',
            ], json_encode($session), 60);
            try {
                DB::transaction(function () use ($id, $process, $action, $member, $url, $session, $rides, $owner): void {
                    DB::table('rides')->where('id', $id)->lockForUpdate()->first();
                    $process->start();
                    $this->assertTrue($process->waitUntil(fn ($type, $chunk) => str_contains($chunk, 'locking')));
                    $this->withToken($member['member_token']);
                    if ($action === 'expiry') {
                        DB::table('rides')->where('id', $id)->update(['expires_at' => now()->getTimestampMs()]);
                        $rides->prune();
                    } elseif ($action === 'stop') {
                        $this->deleteJson($url.'/sharing?generation='.$session['generation'])->assertNoContent();
                    } elseif ($action === 'leave') {
                        $this->deleteJson($url.'/membership')->assertNoContent();
                    } elseif ($action === 'remove') {
                        $rides->remove($owner, $id, $member['member_id']);
                    } else {
                        $rides->end($owner, $id);
                    }
                });
                $closed = in_array($action, ['end', 'expiry'], true);
                $this->assertSame(0, $process->wait());
                $this->assertSame("locking\n".($closed ? 410 : 401), $process->getOutput());
                $this->assertDatabaseMissing('latest_locations', ['member_id' => $member['member_id']]);
                $this->assertDatabaseMissing('ride_sharing_sessions', ['member_id' => $member['member_id']]);
                $snapshot = $this->withToken($leader)->getJson($url.'/snapshot');
                if ($closed) {
                    $snapshot->assertGone();
                } else {
                    $snapshot->assertOk()->assertJsonCount($action === 'stop' ? 2 : 1, 'members');
                    foreach ($snapshot->json('members') as $entry) {
                        $this->assertNull($entry['location']);
                        $this->assertFalse($entry['sharing']);
                    }
                }
            } finally {
                $process->stop();
            }
        }
    }

    public function test_only_one_of_two_concurrent_joins_gets_the_last_slot(): void
    {
        config(['rides.enabled' => true, 'rides.capacity' => 20]);
        $service = app(PrivateRides::class);
        $leader = User::factory()->create();
        $this->beforeApplicationDestroyed(fn () => $leader->delete());
        $ride = $service->create($leader, [
            'title' => 'Final slot', 'display_name' => 'Leader', 'mode' => 'motor_scooter',
            'checkpoint' => ['label' => 'Trailhead', 'latitude' => 25, 'longitude' => 121],
        ]);
        for ($slot = 2; $slot < 20; $slot++) {
            $service->join($ride['code'], 'Rider '.$slot, Str::random(48));
        }

        config(['rides.capacity' => 21]);
        $otherLeader = User::factory()->create();
        $this->beforeApplicationDestroyed(fn () => $otherLeader->delete());
        $other = $service->create($otherLeader, [
            'title' => 'Second room', 'display_name' => 'Other leader', 'mode' => 'motorcycle',
            'checkpoint' => ['label' => 'Start', 'latitude' => 25, 'longitude' => 121],
        ]);
        for ($slot = 2; $slot < 21; $slot++) {
            $service->join($other['code'], 'Rider '.$slot, Str::random(48));
        }

        $worker = <<<'PHP'
            require 'vendor/autoload.php';
            $app = require 'bootstrap/app.php';
            $kernel = $app->make(\Illuminate\Contracts\Http\Kernel::class);
            $kernel->bootstrap();
            \Tests\TestDatabase::verify($app);
            $input = json_decode(stream_get_contents(STDIN), true, flags: JSON_THROW_ON_ERROR);
            $request = \Illuminate\Http\Request::create('/api/v1/ride-invites/redeem', 'POST', [], [], [], [
                'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json', 'HTTP_IDEMPOTENCY_KEY' => $input['key'],
            ], json_encode(['code' => $input['code'], 'display_name' => $input['name']]));
            echo "ready\n";
            $response = $kernel->handle($request);
            echo json_encode(['status' => $response->getStatusCode(), 'code' => json_decode($response->getContent(), true)['code'] ?? null]);
            PHP;

        $processes = [];
        try {
            DB::transaction(function () use ($ride, $other, $worker, &$processes): void {
                DB::table('rides')->where('id', $ride['ride_id'])->lockForUpdate()->first();
                foreach ([$ride, $ride, $other] as $index => $room) {
                    $process = new Process([PHP_BINARY, '-r', $worker], base_path(), [
                        'APP_KEY' => config('app.key'), 'RIDERS_RIDE_ENABLED' => 'true', 'RIDERS_PILOT_REQUIRED' => 'false', 'APP_ENV' => 'testing',
                    ], json_encode(['code' => $room['code'], 'key' => Str::random(48), 'name' => 'Contender '.$index]), 60);
                    $process->start();
                    $processes[] = $process;
                }
                foreach ($processes as $process) {
                    $this->assertTrue($process->waitUntil(fn (string $type, string $chunk): bool => str_contains($chunk, 'ready')));
                }
            });

            $statuses = [];
            foreach ($processes as $process) {
                $process->wait();
                $this->assertTrue($process->isSuccessful());
                $result = json_decode(trim(substr($process->getOutput(), strlen("ready\n"))), true, flags: JSON_THROW_ON_ERROR);
                $statuses[] = $result['status'];
                if ($result['status'] === 409) {
                    $this->assertSame('room_full', $result['code']);
                }
            }
            sort($statuses);
            $this->assertSame([201, 201, 409], $statuses);
            $this->assertSame(21, DB::table('ride_members')->where('ride_id', $other['ride_id'])->count());
            $this->assertSame(20, DB::table('ride_members')->where('ride_id', $ride['ride_id'])->count());
        } finally {
            foreach ($processes as $process) {
                if ($process->isRunning()) {
                    $process->stop();
                }
            }
        }
    }
}
