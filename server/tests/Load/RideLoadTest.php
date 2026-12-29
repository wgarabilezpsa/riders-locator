<?php

namespace Tests\Load;

use App\Models\User;
use App\Services\PilotDevices;
use App\Services\PrivateRides;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;
use Tests\TestCase;

// Opt-in only. Run through tests/mysql.php, never against a hosted database.
class RideLoadTest extends TestCase
{
    use DatabaseTruncation;

    public function test_shared_carrier(): void
    {
        $results = [];
        foreach ([[1, 20], [1, 50], [10, 50]] as [$rooms, $size]) {
            $results[] = $this->scenario($rooms, $size);
        }
        foreach ($results as $result) {
            $this->assertSame(0, $result['errors']);
            $this->assertLessThan(500, max($result['snapshot_p95_ms'], $result['location-beacon_p95_ms']));
        }
    }

    private function scenario(int $rooms, int $size): array
    {
        config(['rides.capacity' => $size, 'rides.enabled' => true]);
        $rides = app(PrivateRides::class);
        $devices = app(PilotDevices::class);
        $clients = [];
        for ($i = 0; $i < $rooms; $i++) {
            $owner = User::factory()->create(['can_lead_rides' => true]);
            $room = $rides->create($owner, [
                'title' => 'Synthetic', 'display_name' => 'Leader', 'mode' => 'motorcycle',
                'checkpoint' => ['label' => 'Start', 'latitude' => 0, 'longitude' => 0],
            ]);
            $id = $room['ride_id'];
            $rides->start($owner, $id);
            for ($slot = 0; $slot < $size; $slot++) {
                $token = $slot === 0
                    ? $owner->createToken('android-rides', ['ride-leader'], now()->addHour())->plainTextToken
                    : $rides->join($room['code'], 'Rider '.$slot, Str::random(48))['member_token'];
                $key = bin2hex(random_bytes(32));
                [, $code] = $devices->issue();
                $devices->enroll(hash('sha256', $key), $code);
                $request = Request::create('/', 'POST', [], [], [], ['HTTP_AUTHORIZATION' => 'Bearer '.$token]);
                $upload = $rides->startSharing($request, $id, Str::random(48))['upload_token'];
                $clients[] = compact('id', 'token', 'key', 'upload', 'size');
            }
        }

        $workers = [];
        $gate = Str::random(24);
        try {
            for ($n = 0; $n < 6; $n++) {
                $batch = array_filter($clients, fn ($k) => $k % 6 === $n, ARRAY_FILTER_USE_KEY);
                $worker = new Process([PHP_BINARY, 'tests/Load/worker.php'], base_path(), [
                    'APP_KEY' => config('app.key'), 'APP_ENV' => 'testing', 'CACHE_STORE' => 'database',
                    'RIDERS_PILOT_REQUIRED' => 'true', 'RIDERS_RIDE_ENABLED' => 'true', 'LOG_CHANNEL' => 'null',
                ], json_encode(compact('gate', 'batch'), JSON_THROW_ON_ERROR), 90);
                $worker->start();
                $workers[] = $worker;
            }
            foreach ($workers as $worker) {
                $this->assertTrue($worker->waitUntil(fn ($type, $chunk) => str_contains($chunk, 'ready')));
            }
            $before = $this->metrics();
            $start = microtime(true) + 0.2;
            DB::table('cache')->insert(['key' => $gate, 'value' => (string) $start, 'expiration' => time() + 90]);
            $samples = [];
            foreach ($workers as $worker) {
                $this->assertSame(0, $worker->wait());
                array_push($samples, ...json_decode(substr($worker->getOutput(), 6), true, flags: JSON_THROW_ON_ERROR));
            }
            $after = $this->metrics();
            $result = [
                'rooms' => $rooms, 'size' => $size, 'requests' => count($samples),
                'errors' => count(array_filter(array_column($samples, 'error'))),
                '429' => count(array_keys(array_column($samples, 'status'), 429)),
                'waits' => $after['Innodb_row_lock_waits'] - $before['Innodb_row_lock_waits'],
                'wait_ms' => $after['Innodb_row_lock_time'] - $before['Innodb_row_lock_time'],
                'peak_connections' => $after['Max_used_connections'],
                'bytes' => array_sum(array_column($samples, 'bytes')),
                'max_snapshot_bytes' => max(array_column($samples, 'bytes')),
                'max_delay_ms' => max(array_column($samples, 'delay')),
            ];
            foreach (['snapshot', 'location-beacon'] as $endpoint) {
                $times = array_column(array_filter($samples, fn ($s) => $s['endpoint'] === $endpoint), 'ms');
                sort($times);
                $result[$endpoint.'_p95_ms'] = $times[(int) ceil(count($times) * .95) - 1];
            }
            fwrite(STDERR, json_encode($result)."\n");
            $this->assertCount($rooms * $size * 8, $samples);

            return $result;
        } finally {
            foreach ($workers as $worker) {
                $worker->stop();
            }
        }
    }

    private function metrics(): array
    {
        return array_column(DB::select("SHOW GLOBAL STATUS WHERE Variable_name IN
            ('Innodb_row_lock_waits','Innodb_row_lock_time','Max_used_connections')"), 'Value', 'Variable_name');
    }
}
