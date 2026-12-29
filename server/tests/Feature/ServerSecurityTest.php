<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\PilotDevices;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Tests\TestCase;

class ServerSecurityTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['rides.enabled' => true, 'rides.pilot_required' => true]);
    }

    public function test_device_access_is_required_for_leader_rider_and_beacon_requests(): void
    {
        [$id, $code] = app(PilotDevices::class)->issue();
        $headers = ['X-Riders-Pilot-Key' => bin2hex(random_bytes(32))];
        $enroll = $headers + ['X-Riders-Enrollment-Code' => $code];
        $url = '/api/v1/pilot-access';
        $this->getJson($url, $headers)->assertForbidden();
        $this->postJson($url, [], $enroll)->assertNoContent()->assertHeader('X-Riders-Pilot-Access', 'ok');
        $this->postJson($url, [], $enroll)->assertConflict()->assertJsonPath('code', 'device_already_enrolled');
        $this->postJson($url, [], ['X-Riders-Pilot-Key' => bin2hex(random_bytes(32))] + $enroll)
            ->assertConflict()->assertJsonPath('code', 'pilot_key_used');
        $this->getJson($url, $headers)->assertNoContent();

        $user = User::factory()->create(['can_lead_rides' => true]);
        $credentials = ['email' => $user->email, 'password' => 'password'];
        $this->postJson('/api/v1/leader/login', $credentials)->assertForbidden();
        $token = $this->postJson('/api/v1/leader/login', $credentials, $headers)->assertOk()->json('leader_token');
        $this->withToken($token)->getJson('/api/v1/rides')->assertForbidden();
        $this->getJson('/api/v1/rides', $headers)->assertOk();
        $created = $this->postJson('/api/v1/rides', [
            'title' => 'Test ride', 'display_name' => 'Leader', 'mode' => 'motorcycle',
            'checkpoint' => ['label' => 'Start', 'latitude' => 25, 'longitude' => 121],
        ], $headers)->assertCreated()->json();
        $ride = '/api/v1/rides/'.$created['ride_id'];
        $this->postJson($ride.'/start', [], $headers)->assertNoContent();
        $key = ['Idempotency-Key' => Str::random(48)];
        $this->postJson('/api/v1/ride-invites/redeem', ['code' => $created['code'], 'display_name' => 'Rider'], $key)
            ->assertForbidden();
        $member = $this->postJson('/api/v1/ride-invites/redeem', [
            'code' => $created['code'], 'display_name' => 'Rider',
        ], $headers + $key)->assertCreated()->assertHeader('Cache-Control', 'no-store, private')->json('member_token');
        $session = $this->postJson($ride.'/sharing', [], $headers + $key)->assertCreated()
            ->assertHeader('Cache-Control', 'no-store, private')->json();
        $fix = ['latitude' => 25, 'longitude' => 121, 'timestamp' => now()->getTimestampMs(), 'accuracy' => 10];
        $this->withToken($session['upload_token'])->postJson($session['upload_endpoint'], $fix)->assertForbidden();
        $this->postJson($session['upload_endpoint'], $fix, $headers)->assertNoContent();
        $this->artisan('rides:device', ['--revoke' => $id])->assertSuccessful();
        $this->postJson($session['upload_endpoint'], $fix, $headers)->assertForbidden();
        foreach ([$member, $token] as $credential) {
            $this->withToken($credential)->getJson($ride.'/snapshot', $headers)->assertForbidden()
                ->assertExactJson(['code' => 'pilot_access_denied']);
            $this->postJson($ride.'/sharing', [], $headers + $key)->assertForbidden();
        }
        $this->getJson($url, $headers)->assertForbidden();
    }

    public function test_expiry_applies_without_cleanup(): void
    {
        $this->freezeSecond();
        $headers = ['X-Riders-Pilot-Key' => bin2hex(random_bytes(32))];
        $url = '/api/v1/pilot-access';
        [, $code] = app(PilotDevices::class)->issue();
        $this->travel(config('rides.enrollment_minutes'))->minutes();
        $this->postJson($url, [], $headers + ['X-Riders-Enrollment-Code' => $code])->assertForbidden();
        [, $code] = app(PilotDevices::class)->issue();
        $this->postJson($url, [], $headers + ['X-Riders-Enrollment-Code' => $code])->assertNoContent();
        $this->travel(config('rides.device_hours'))->hours();
        $this->getJson($url, $headers)->assertForbidden();
        $this->artisan('rides:prune')->assertSuccessful();
        $this->assertDatabaseCount('pilot_devices', 0);
    }

    public function test_api_rejects_ambiguous_credentials_and_unexpected_inputs(): void
    {
        $url = '/api/v1/leader/login';
        $this->postJson($url.'?password=example')->assertBadRequest();
        $this->postJson($url, [], ['Authorization' => 'Bearer abc, Bearer def'])->assertUnauthorized();
        $this->post($url, ['email' => 'example'])->assertStatus(415);
        $this->postJson($url, ['password' => str_repeat('a', 16400)])->assertStatus(413);
        $this->getJson('/api/v1/rides', ['Origin' => 'https://example.org'])->assertForbidden()
            ->assertHeaderMissing('Access-Control-Allow-Origin')->assertHeader('Cache-Control', 'no-store, private');
    }

    public function test_android_download_requires_the_configured_artifact(): void
    {
        $this->get('/')->assertOk()->assertDontSee('Download APK');
        $this->get('/download/android')->assertNotFound();
        config(['rides.android_sha256' => '../invalid']);
        $this->get('/download/android')->assertNotFound();

        $release = random_bytes(64);
        $hash = hash('sha256', $release);
        config(['rides.android_sha256' => $hash]);
        $this->app->useStoragePath($this->app->storagePath().'/framework/testing/'.Str::ulid());
        $path = storage_path("app/private/releases/{$hash}.apk");
        mkdir(dirname($path), 0700, true);
        file_put_contents($path, $release);
        try {
            $this->get('/')->assertSee('Download APK')->assertSee($hash);
            $this->get('/download/android')->assertDownload('riders-locator.apk')
                ->assertHeader('Content-Type', 'application/vnd.android.package-archive');
            file_put_contents($path, 'changed');
            $this->get('/download/android')->assertNotFound();
        } finally {
            unlink($path);
        }
    }

    public function test_only_verified_devices_receive_separate_carrier_budgets(): void
    {
        config(['trustedproxy.proxies' => []]);
        for ($i = 1; $i <= 91; $i++) {
            $response = $this->getJson('/api/v1/rides', [
                'X-Riders-Pilot-Key' => bin2hex(random_bytes(32)), 'X-Forwarded-For' => '192.0.2.'.$i,
            ]);
            $response->assertStatus($i <= 90 ? 403 : 429);
        }
        $devices = app(PilotDevices::class);
        $user = User::factory()->create(['can_lead_rides' => true]);
        foreach ([1, 2] as $number) {
            [, $code] = $devices->issue();
            $key = bin2hex(random_bytes(32));
            $devices->enroll(hash('sha256', $key), $code);
            $headers = ['X-Riders-Pilot-Key' => $key];
            $token = $user->createToken('android-rides', ['ride-leader'], now()->addHour())->plainTextToken;
            $this->withToken($token)->getJson('/api/v1/rides', $headers)->assertOk();
            if ($number === 1) {
                for ($i = 1; $i < 90; $i++) {
                    $this->getJson('/api/v1/rides', $headers)->assertOk();
                }
                $this->getJson('/api/v1/rides', $headers)->assertTooManyRequests();
            }
        }
        RateLimiter::increment('ride-leader:'.$user->id, 60, 89);
        $this->getJson('/api/v1/rides', $headers)->assertTooManyRequests()->assertHeader('Retry-After');
        for ($i = 1; $i <= 9; $i++) {
            $this->postJson('/api/v1/ride-invites/redeem', [], $headers)->assertStatus($i <= 8 ? 422 : 429);
        }
    }

    public function test_api_exception_reports_omit_request_and_exception_details(): void
    {
        Log::spy();
        app('router')->get('api/test-report', function () {
            throw new \RuntimeException('synthetic sensitive message');
        });
        $this->getJson('/api/test-report', ['Idempotency-Key' => Str::random(48)])
            ->assertStatus(500)->assertHeader('Cache-Control', 'no-store, private');
        Log::shouldHaveReceived('error')->once()->with('API request failed.', ['exception_type' => \RuntimeException::class]);
        Log::shouldHaveReceived('error')->once();
    }

    public function test_leader_login_is_throttled_across_addresses(): void
    {
        config(['rides.pilot_required' => false]);
        for ($i = 1; $i <= 9; $i++) {
            $response = $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.'.$i])
                ->postJson('/api/v1/leader/login', ['email' => 'leader@example.org', 'password' => 'wrong']);
            if ($i < 9) {
                $response->assertUnauthorized();
            }
        }
        $response->assertTooManyRequests()->assertHeader('Retry-After');
    }
}
