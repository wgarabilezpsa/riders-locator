<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\PilotDevices;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Tests\TestCase;

class RideContractTest extends TestCase
{
    use RefreshDatabase;

    public function test_v1_examples_match_the_enrolled_http_flow(): void
    {
        $api = json_decode(file_get_contents(base_path('../fixtures/ride-api-v1.json')), true, flags: JSON_THROW_ON_ERROR);
        config(['rides.enabled' => true, 'rides.pilot_required' => true, 'rides.capacity' => 20,
            'rides.lifetime_minutes' => 720, 'rides.leader_hours' => 24]);
        $this->travelTo(Carbon::createFromTimestampUTC(1800000000));
        User::factory()->create(['email' => $api['login']['request']['email'], 'can_lead_rides' => true]);
        [, $code] = app(PilotDevices::class)->issue();
        $headers = ['X-Riders-Pilot-Key' => bin2hex(random_bytes(32))];
        $api['enroll']['headers'] = ['X-Riders-Enrollment-Code' => $code];
        $api['login']['request']['password'] = 'password';
        $tokens = $params = [];
        foreach (['enroll', 'login', 'create', 'join', 'activate', 'share', 'beacon', 'snapshot', 'stop', 'close', 'logout'] as $operation) {
            $example = $api[$operation];
            $extra = $example['headers'] ?? [];
            if (isset($extra['Idempotency-Key'])) {
                $extra['Idempotency-Key'] = Str::random(48);
            }
            if (isset($example['bearer'])) {
                $extra['Authorization'] = 'Bearer '.$tokens[$example['bearer']];
            }
            if (in_array($operation, ['share', 'beacon', 'snapshot'], true)) {
                $this->travel(1)->second();
            }
            $response = $this->json($example['method'], strtr($example['path'], $params), $example['request'] ?? [], $headers + $extra)
                ->assertStatus($example['status'])->assertHeader('Cache-Control', 'no-store, private');
            foreach ($example['response_headers'] ?? [] as $key => $value) {
                $response->assertHeader($key, $value);
            }
            if ($example['status'] === 204) {
                $response->assertNoContent();

                continue;
            }
            $body = $response->json();
            $this->assertEqualsCanonicalizing(array_keys($example['response']), array_keys($body));
            if ($operation === 'login') {
                $tokens['leader'] = $body['leader_token'];
            } elseif ($operation === 'create') {
                $params['{ride}'] = $body['ride_id'];
                $api['join']['request']['code'] = $body['code'];
            } elseif ($operation === 'join') {
                $tokens['member'] = $body['member_token'];
                $member = $body['member_id'];
            } elseif ($operation === 'share') {
                $tokens['upload'] = $body['upload_token'];
                $params['{generation}'] = $body['generation'];
                $this->assertSame(strtr($api['beacon']['path'], $params), $body['upload_endpoint']);
            } elseif ($operation === 'snapshot') {
                $expected = $example['response'];
                $expected['ride']['id'] = $params['{ride}'];
                $expected['viewer']['generation'] = $params['{generation}'];
                $expected['members'][0]['id'] = $body['members'][0]['id'];
                $expected['members'][1]['id'] = $expected['viewer']['member_id'] = $member;
                $response->assertExactJson($expected);
            }
        }
    }
}
