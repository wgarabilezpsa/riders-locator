<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class PrivateRideTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['rides.enabled' => true, 'app.key' => 'base64:'.base64_encode(random_bytes(32))]);
    }

    public function test_leader_can_create_invite_start_and_close_a_ride(): void
    {
        $leader = $this->leader();
        $created = $this->createRide($leader);
        $this->assertMatchesRegularExpression('/\A[0-9]{8}\z/', $created['code']);
        $url = '/api/v1/rides/'.$created['ride_id'];
        $rider = $this->join($created['code'], Str::random(48));

        $this->withToken($rider['member_token'])->getJson($url.'/snapshot')
            ->assertOk()->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonPath('ride.status', 'lobby')
            ->assertJsonPath('checkpoint.label', 'Trailhead')
            ->assertJsonCount(2, 'members');
        $this->withToken($rider['member_token'])->postJson($url.'/start')->assertUnauthorized();
        $this->withToken($leader)->putJson($url.'/sweep', ['member_id' => $rider['member_id']])->assertNoContent();
        $this->withToken($leader)->postJson($url.'/start')->assertNoContent();
        $this->withToken($leader)->getJson($url.'/snapshot')->assertOk()
            ->assertJsonPath('ride.status', 'active')
            ->assertJsonFragment(['role' => 'sweep']);
        $this->withToken($leader)->postJson($url.'/end')->assertNoContent();
        $this->withToken($rider['member_token'])->getJson($url.'/snapshot')
            ->assertGone()->assertExactJson(['code' => 'ride_closed']);
        $this->assertDatabaseHas('rides', ['id' => $created['ride_id'], 'status' => 'ended', 'checkpoint_label' => null]);
        $this->assertDatabaseHas('ride_join_replays', ['member_id' => $rider['member_id'], 'encrypted_token' => null]);
    }

    public function test_join_replay_survives_rotation_and_removal_revokes_both_access_and_the_current_code(): void
    {
        $leader = $this->leader();
        $created = $this->createRide($leader);
        $url = '/api/v1/rides/'.$created['ride_id'];
        $retryKey = Str::random(48);
        $rider = $this->join($created['code'], $retryKey);
        $other = $this->join($created['code'], Str::random(48));
        $rotatedCode = $this->withToken($leader)->putJson($url.'/invite')->assertOk()->json('code');

        $this->assertSame($rider, $this->join($created['code'], $retryKey));
        $this->postJson('/api/v1/ride-invites/redeem', ['code' => $created['code'], 'display_name' => 'Edited'], ['Idempotency-Key' => $retryKey])
            ->assertConflict()->assertJsonPath('code', 'idempotency_conflict');
        $this->postJson('/api/v1/ride-invites/redeem', ['code' => $created['code'], 'display_name' => 'Late rider'], ['Idempotency-Key' => Str::random(48)])
            ->assertNotFound()->assertJsonPath('code', 'invalid_invite');
        $this->withToken($leader)->deleteJson($url.'/members/'.$rider['member_id'])->assertNoContent();
        $this->postJson('/api/v1/ride-invites/redeem', ['code' => $rotatedCode, 'display_name' => 'Late rider'], ['Idempotency-Key' => Str::random(48)])
            ->assertNotFound()->assertJsonPath('code', 'invalid_invite');
        $this->postJson('/api/v1/ride-invites/redeem', ['code' => $created['code'], 'display_name' => 'Rider'], ['Idempotency-Key' => $retryKey])
            ->assertConflict()->assertJsonPath('code', 'replay_unavailable');
        $this->withToken($rider['member_token'])->getJson($url.'/snapshot')->assertForbidden()
            ->assertJsonPath('code', 'membership_revoked');
        $this->withToken($other['member_token'])->getJson($url.'/snapshot')->assertOk()->assertJsonCount(2, 'members');
        $this->withToken($other['member_token'])->deleteJson($url.'/membership')->assertNoContent();
        $this->withToken($leader)->getJson($url.'/snapshot')->assertOk()->assertJsonCount(1, 'members');
    }

    public function test_expired_replay_does_not_create_a_second_membership_and_expiry_hides_room_data_immediately(): void
    {
        $leader = $this->leader();
        $created = $this->createRide($leader);
        $retryKey = Str::random(48);
        $rider = $this->join($created['code'], $retryKey);
        $this->travel(16)->minutes();
        $this->artisan('rides:prune')->assertExitCode(0);
        $this->postJson('/api/v1/ride-invites/redeem', ['code' => $created['code'], 'display_name' => 'Rider'], ['Idempotency-Key' => $retryKey])
            ->assertConflict()->assertJsonPath('code', 'replay_expired');
        $this->assertSame(2, DB::table('ride_members')->where('ride_id', $created['ride_id'])->count());
        $this->travel(12)->hours();
        $this->withToken($rider['member_token'])->getJson('/api/v1/rides/'.$created['ride_id'].'/snapshot')->assertGone();
        $this->artisan('rides:prune')->assertExitCode(0);
        $this->assertDatabaseHas('rides', ['id' => $created['ride_id'], 'status' => 'expired', 'checkpoint_label' => null]);
    }

    public function test_credentials_and_member_ids_are_scoped_to_the_ride(): void
    {
        $first = $this->leader();
        $second = $this->leader();
        $ride = $this->createRide($first);
        $elsewhere = $this->createRide($second);
        $rider = $this->join($ride['code'], Str::random(48));
        $this->withToken($second)->getJson('/api/v1/rides/'.$ride['ride_id'].'/snapshot')->assertNotFound();
        $this->withToken($first)->deleteJson('/api/v1/rides/'.$elsewhere['ride_id'].'/members/'.$rider['member_id'])->assertNotFound();
        $this->withToken($second)->deleteJson('/api/v1/rides/'.$elsewhere['ride_id'].'/members/'.$rider['member_id'])->assertNotFound();
        $this->withToken($rider['member_token'])->getJson('/api/v1/rides/'.$elsewhere['ride_id'].'/snapshot')->assertNotFound();
        $this->withToken($first)->postJson('/api/v1/leader/logout')->assertNoContent();
        $this->withToken($first)->getJson('/api/v1/rides')->assertUnauthorized();
    }

    private function leader(): string
    {
        $user = User::factory()->create();
        $user->forceFill(['can_lead_rides' => true])->save();

        return $this->postJson('/api/v1/leader/login', ['email' => $user->email, 'password' => 'password'])
            ->assertOk()->json('leader_token');
    }

    public function test_join_rejects_non_decimal_codes_and_accepts_a_code_with_a_leading_zero(): void
    {
        $leader = $this->leader();
        $created = $this->createRide($leader);
        DB::table('ride_invites')->where('ride_id', $created['ride_id'])->update([
            'code_hash' => hash_hmac('sha256', '01234567', (string) config('app.key')),
        ]);
        foreach (['1234567', '123456789', '1234567A', str_repeat('a', 32)] as $code) {
            $this->postJson('/api/v1/ride-invites/redeem', [
                'code' => $code, 'display_name' => 'Rider',
            ], ['Idempotency-Key' => Str::random(48)])->assertUnprocessable();
        }
        $this->join('01234567', Str::random(48));
    }

    private function createRide(string $leader): array
    {
        return $this->withToken($leader)->postJson('/api/v1/rides', [
            'title' => 'Sunday loop', 'mode' => 'motor_scooter', 'display_name' => 'Mina',
            'checkpoint' => ['label' => 'Trailhead', 'latitude' => 25, 'longitude' => 121],
        ])->assertCreated()->json();
    }

    private function join(string $code, string $key): array
    {
        return $this->postJson('/api/v1/ride-invites/redeem', ['code' => $code, 'display_name' => 'Rider'], ['Idempotency-Key' => $key])
            ->assertCreated()->json();
    }
}
