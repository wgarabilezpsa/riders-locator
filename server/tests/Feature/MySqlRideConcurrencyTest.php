<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\PrivateRides;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class MySqlRideConcurrencyTest extends TestCase
{
    public function test_only_one_of_two_concurrent_joins_gets_the_last_slot(): void
    {
        if (DB::getDefaultConnection() !== 'mysql' || ! str_ends_with((string) config('database.connections.mysql.database'), '_testing')) {
            $this->markTestSkipped('This integration test requires a dedicated MySQL database ending in _testing.');
        }
        $this->artisan('migrate', ['--force' => true])->assertExitCode(0);
        config(['rides.enabled' => true, 'app.key' => 'base64:'.base64_encode(random_bytes(32))]);
        $service = app(PrivateRides::class);
        $leader = User::factory()->create();
        $ride = $service->create($leader, [
            'title' => 'Final slot', 'display_name' => 'Leader', 'mode' => 'motor_scooter',
            'checkpoint' => ['label' => 'Trailhead', 'latitude' => 25, 'longitude' => 121],
        ]);
        for ($slot = 2; $slot < 20; $slot++) {
            $service->join($ride['code'], 'Rider '.$slot, Str::random(48));
        }

        $worker = <<<'PHP'
            require 'vendor/autoload.php';
            $app = require 'bootstrap/app.php';
            $kernel = $app->make(\Illuminate\Contracts\Http\Kernel::class);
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
            DB::transaction(function () use ($ride, $worker, &$processes): void {
                DB::table('rides')->where('id', $ride['ride_id'])->lockForUpdate()->first();
                foreach (['First contender', 'Second contender'] as $name) {
                    $process = new Process([PHP_BINARY, '-r', $worker], base_path(), [
                        'APP_KEY' => config('app.key'), 'RIDERS_RIDE_ENABLED' => 'true',
                    ], json_encode(['code' => $ride['code'], 'key' => Str::random(48), 'name' => $name]), 60);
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
            $this->assertSame([201, 409], $statuses);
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
