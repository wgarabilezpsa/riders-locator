<?php

use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Tests\TestDatabase;

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$kernel = $app->make(Kernel::class);
$kernel->bootstrap();
TestDatabase::verify($app);
$input = json_decode(stream_get_contents(STDIN), true, flags: JSON_THROW_ON_ERROR);
$samples = [];
// Warm each route before synchronizing the measured bursts across workers.
$start = microtime(true);
foreach ([[-2, true], [-1, false], [0, true], [0, false], [3, false], [5, true], [6, false], [9, false], [10, true], [10, false]] as [$second, $write]) {
    if ($second === 0 && $write) {
        echo "ready\n";
        while (! ($start = DB::table('cache')->where('key', $input['gate'])->value('value'))) {
            usleep(20000);
        }
    }
    $due = $start + $second;
    usleep(max(0, (int) (($due - microtime(true)) * 1e6)));
    foreach ($input['batch'] as $client) {
        $endpoint = $write ? 'location-beacon' : 'snapshot';
        $body = $write ? json_encode(['latitude' => 0, 'longitude' => 0, 'accuracy' => 5, 'timestamp' => now()->getTimestampMs()]) : '';
        $request = Request::create('/api/v1/rides/'.$client['id'].'/'.$endpoint, $write ? 'POST' : 'GET', [], [], [], [
            'REMOTE_ADDR' => '192.0.2.1', 'HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/json',
            'HTTP_X_RIDERS_PILOT_KEY' => $client['key'], 'HTTP_AUTHORIZATION' => 'Bearer '.$client[$write ? 'upload' : 'token'],
        ], $body);
        $delay = round((microtime(true) - $due) * 1000);
        $begin = hrtime(true);
        $response = $kernel->handle($request);
        $ms = round((hrtime(true) - $begin) / 1e6, 2);
        $status = $response->getStatusCode();
        $bytes = strlen($response->getContent());
        $data = json_decode($response->getContent(), true);
        $error = $write ? $status !== 204 : ($status !== 200 || ($data['ride']['id'] ?? null) !== $client['id']
            || count($data['members'] ?? []) !== $client['size'] || ($data['ride']['remaining_places'] ?? null) !== 0);
        $kernel->terminate($request, $response);
        if ($second < 0) {
            if ($error) {
                throw new RuntimeException('Warmup failed with HTTP '.$status);
            }
            break;
        }
        $samples[] = compact('endpoint', 'delay', 'ms', 'status', 'error', 'bytes');
    }
}
echo json_encode($samples, JSON_THROW_ON_ERROR);
