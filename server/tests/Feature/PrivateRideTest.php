<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\PrivateRides;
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
        config(['rides.enabled' => true]);
    }

    public function test_full_room_allows_replay_and_frees_a_place_when_a_rider_leaves(): void
    {
        $leader = $this->leader();
        config(['rides.capacity' => 2]);
        $room = $this->createRide($leader);
        $this->assertSame(2, $room['capacity']);
        $this->assertSame(1, $room['remaining_places']);
        config(['rides.capacity' => 50]);
        $this->assertSame(49, $this->createRide($this->leader())['remaining_places']);

        $url = '/api/v1/rides/'.$room['ride_id'];
        $key = Str::random(48);
        $member = $this->join($room['code'], $key);
        $this->assertSame($member, $this->join($room['code'], $key));
        $this->postJson('/api/v1/ride-invites/redeem', [
            'code' => $room['code'], 'display_name' => 'Another',
        ], ['Idempotency-Key' => Str::random(48)])->assertConflict()->assertJsonPath('code', 'room_full');
        $this->withToken($member['member_token'])->getJson($url.'/snapshot')->assertOk()
            ->assertJsonPath('ride.capacity', 2)->assertJsonPath('ride.remaining_places', 0);
        $this->deleteJson($url.'/membership')->assertNoContent();
        $this->withToken($leader)->getJson($url.'/snapshot')->assertOk()->assertJsonPath('ride.remaining_places', 1);
        $this->assertNotSame($member['member_id'], $this->join($room['code'], Str::random(48))['member_id']);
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
        $this->assertDatabaseCount('ride_credentials', 0);
        $this->assertDatabaseCount('ride_invites', 0);
        $this->assertDatabaseCount('ride_join_replays', 0);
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

    public function test_live_locations_are_opt_in_and_scoped_to_the_active_ride(): void
    {
        $leader = $this->leader();
        $ride = $this->createRide($leader);
        $url = '/api/v1/rides/'.$ride['ride_id'];
        $rider = $this->join($ride['code'], Str::random(48))['member_token'];
        $headers = ['Idempotency-Key' => Str::random(48)];
        $this->withToken($rider)->postJson($url.'/sharing', [], $headers)->assertConflict();
        $this->withToken($leader)->postJson($url.'/start')->assertNoContent();
        $this->getJson($url.'/snapshot')->assertJsonPath('members.0.sharing', false)->assertJsonPath('members.1.sharing', false);

        $leaderSession = $this->postJson($url.'/sharing', [], $headers)->assertCreated()->json();
        $session = $this->withToken($rider)->postJson($url.'/sharing', [], $headers)->assertCreated()->json();
        $this->postJson($url.'/sharing', [], $headers)->assertJsonPath('upload_token', $session['upload_token']);
        $this->assertSame($url.'/location-beacon', $session['upload_endpoint']);
        $fix = ['latitude' => 25.03, 'longitude' => 121.56, 'accuracy' => 18.5, 'timestamp' => now()->getTimestampMs()];
        $this->postJson($url.'/location-beacon', $fix)->assertUnauthorized();
        $this->withToken($session['upload_token'])->getJson($url.'/snapshot')->assertUnauthorized();
        $this->postJson($url.'/location-beacon', $fix)->assertNoContent();
        $this->postJson($url.'/location-beacon', ['latitude' => 23] + $fix)->assertNoContent();
        $this->postJson($url.'/location-beacon', ['timestamp' => $fix['timestamp'] - 1, 'latitude' => 24] + $fix)->assertNoContent();
        $this->postJson($url.'/location-beacon', ['timestamp' => now()->getTimestampMs() + 60_000] + $fix)->assertUnprocessable();
        $this->assertDatabaseHas('latest_locations', ['captured_at' => $fix['timestamp'], 'latitude' => $fix['latitude']]);
        $this->postJson($url.'/location-beacon', ['timestamp' => $fix['timestamp'] + 1] + $fix)->assertNoContent();
        $this->assertDatabaseHas('ride_sharing_sessions', ['last_capture_at' => $fix['timestamp'] + 1]);
        $this->postJson($url.'/location-beacon', ['timestamp' => $fix['timestamp'] - 31_000] + $fix)->assertUnprocessable();
        $this->postJson($url.'/location-beacon', ['latitude' => 91] + $fix)->assertUnprocessable();
        $this->withToken($leaderSession['upload_token'])->postJson($url.'/location-beacon', ['latitude' => 25.06] + $fix)->assertNoContent();
        foreach ([$rider, $leader] as $viewer) {
            $snapshot = $this->withToken($viewer)->getJson($url.'/snapshot')->assertOk()->json();
            $positions = collect($snapshot['members'])->keyBy('role');
            $this->assertSame(25.03, $positions['rider']['location']['latitude']);
            $this->assertSame(25.06, $positions['leader']['location']['latitude']);
            $this->assertArrayNotHasKey('upload_token', $snapshot['viewer']);
        }
        $this->withToken($leader)->deleteJson($url.'/sharing?generation='.$session['generation'])->assertNoContent();
        $this->assertDatabaseCount('latest_locations', 2);
        $this->postJson('/api/v1/leader/logout')->assertNoContent();
        $this->assertDatabaseCount('latest_locations', 1);
        $this->withToken($leaderSession['upload_token'])->postJson($url.'/location-beacon', $fix)->assertUnauthorized();
        $this->withToken($rider)->getJson($url.'/snapshot')->assertOk()->assertJsonPath('members.0.sharing', false);
        $this->withToken($rider)->deleteJson($url.'/membership')->assertNoContent();
        $this->assertDatabaseCount('latest_locations', 0);
    }

    public function test_stale_stops_and_retries_cannot_restore_or_cancel_a_newer_location(): void
    {
        $leader = $this->leader();
        $url = '/api/v1/rides/'.$this->createRide($leader)['ride_id'];
        $this->withToken($leader)->postJson($url.'/start')->assertNoContent();
        $headers = ['Idempotency-Key' => Str::random(48)];
        $old = $this->postJson($url.'/sharing', [], $headers)->assertCreated()->json();
        $new = $this->postJson($url.'/sharing', [], ['Idempotency-Key' => Str::random(48)])->assertCreated()->json();
        $this->postJson($url.'/sharing', [], $headers)->assertConflict();
        $this->deleteJson($url.'/sharing?generation='.$old['generation'])->assertNoContent();
        $fix = ['latitude' => 25, 'longitude' => 121, 'accuracy' => 8, 'timestamp' => now()->getTimestampMs()];
        $this->withToken($old['upload_token'])->postJson($url.'/location-beacon', $fix)->assertUnauthorized();
        $this->withToken($new['upload_token'])->postJson($url.'/location-beacon', $fix)->assertNoContent();
        $this->travel(5)->minutes();
        $this->withToken($leader)->getJson($url.'/snapshot')->assertJsonPath('members.0.location', null);
        app(PrivateRides::class)->prune();
        $this->assertDatabaseCount('latest_locations', 0);
        $this->assertDatabaseHas('ride_sharing_sessions', ['last_capture_at' => $fix['timestamp']]);
        $this->withToken($new['upload_token'])->postJson($url.'/location-beacon', ['timestamp' => now()->getTimestampMs()] + $fix)->assertNoContent();
        $this->withToken($leader)->deleteJson($url.'/sharing?generation='.$new['generation'])->assertNoContent();
        $this->deleteJson($url.'/sharing?generation='.$new['generation'])->assertNoContent();
        $this->assertDatabaseCount('latest_locations', 0);
        $this->withToken($new['upload_token'])->postJson($url.'/location-beacon', $fix)->assertUnauthorized();
    }

    public function test_the_leader_can_plan_ordered_stops_and_change_the_active_checkpoint(): void
    {
        $leader = $this->leader();
        $stops = [
            ['label' => 'Station', 'latitude' => 25.01, 'longitude' => 121.5],
            ['label' => 'Cafe', 'address' => 'North Road', 'latitude' => 25.05, 'longitude' => 121.6],
            ['label' => 'Park', 'latitude' => 25.06, 'longitude' => 121.7],
        ];
        $created = $this->withToken($leader)->postJson('/api/v1/rides', [
            'title' => 'City tour', 'mode' => 'motor_scooter', 'display_name' => 'Mina', 'stops' => $stops,
        ])->assertCreated()->json();
        $url = '/api/v1/rides/'.$created['ride_id'];
        $rider = $this->join($created['code'], Str::random(48))['member_token'];
        $this->withToken($rider)->getJson($url.'/snapshot')->assertJsonCount(3, 'stops')
            ->assertJsonPath('checkpoint.label', 'Station')->assertJsonPath('current_stop', 0);
        $edit = ['stops' => array_reverse($stops), 'revision' => 1];
        $this->putJson($url.'/itinerary', $edit)->assertUnauthorized();
        $this->withToken($leader)->putJson($url.'/itinerary', $edit)->assertNoContent();
        $this->putJson($url.'/itinerary', $edit)->assertConflict();
        $this->putJson($url.'/itinerary', ['stops' => [], 'revision' => 2])->assertUnprocessable();
        $this->putJson($url.'/itinerary', ['stops' => array_fill(0, 21, $stops[0]), 'revision' => 2])->assertUnprocessable();
        $this->putJson($url.'/checkpoint', ['index' => 1, 'revision' => 2])->assertConflict();
        $this->postJson($url.'/start')->assertNoContent();
        $this->putJson($url.'/itinerary', ['stops' => $stops, 'revision' => 2])->assertConflict();
        $this->putJson($url.'/checkpoint', ['index' => 9, 'revision' => 2])->assertNotFound();
        $this->putJson($url.'/checkpoint', ['index' => 1, 'revision' => 2])->assertNoContent();
        $this->putJson($url.'/checkpoint', ['index' => 2, 'revision' => 2])->assertConflict();
        $this->withToken($rider)->getJson($url.'/snapshot')->assertJsonPath('stops.0.label', 'Park')
            ->assertJsonPath('current_stop', 1)->assertJsonPath('checkpoint.label', 'Cafe')
            ->assertJsonPath('checkpoint.address', 'North Road')->assertJsonPath('checkpoint.revision', 3);
        $this->withToken($leader)->postJson($url.'/end')->assertNoContent();
        $this->assertDatabaseHas('rides', ['id' => $created['ride_id'], 'stops' => null, 'checkpoint_label' => null]);
    }

    public function test_pins_are_scoped_to_the_author_and_promotion_copies_the_selected_revision(): void
    {
        $leader = $this->leader();
        $ride = $this->createRide($leader);
        $url = '/api/v1/rides/'.$ride['ride_id'];
        $rider = $this->join($ride['code'], Str::random(48));
        $token = $rider['member_token'];
        $pin = ['label' => 'Cafe', 'latitude' => 25.03, 'longitude' => 121.56];
        $this->withToken($token)->putJson($url.'/pin', $pin)->assertConflict();
        $this->withToken($leader)->postJson($url.'/start')->assertNoContent();
        $this->withToken($token)->putJson($url.'/pin', $pin + ['member_id' => $ride['ride_id']])->assertNoContent();
        $saved = $this->getJson($url.'/snapshot')->assertJsonCount(1, 'pins')
            ->assertJsonPath('pins.0.member_id', $rider['member_id'])
            ->assertJsonPath('pins.0.author', 'Rider')->json('pins.0');
        $selection = ['pin_id' => $saved['id'], 'pin_revision' => 1, 'revision' => 1];
        $this->putJson($url.'/checkpoint', $selection)->assertUnauthorized();
        $this->deleteJson($url.'/members/'.$rider['member_id'].'/pin')->assertUnauthorized();
        $this->putJson($url.'/pin', ['label' => 'Bakery'] + $pin)->assertNoContent();
        $this->withToken($leader)->putJson($url.'/checkpoint', $selection)->assertConflict()->assertJsonPath('code', 'pin_changed');
        $this->putJson($url.'/checkpoint', ['pin_revision' => 2] + $selection)->assertNoContent();
        $this->withToken($token)->putJson($url.'/pin', ['latitude' => 24] + $pin)->assertNoContent();
        $this->deleteJson($url.'/pin')->assertNoContent();
        $this->getJson($url.'/snapshot')->assertJsonCount(0, 'pins')
            ->assertJsonPath('current_stop', null)->assertJsonPath('checkpoint.revision', 2)
            ->assertJsonPath('checkpoint.label', 'Bakery')->assertJsonPath('checkpoint.latitude', 25.03);
        $this->withToken($leader)->putJson($url.'/checkpoint', ['index' => 0, 'revision' => 2])->assertNoContent();
        $this->getJson($url.'/snapshot')->assertJsonPath('checkpoint.label', 'Trailhead');
        $this->withToken($token)->putJson($url.'/pin', $pin)->assertNoContent();
        $this->withToken($leader)->deleteJson($url.'/members/'.$rider['member_id'].'/pin')->assertNoContent();
        $this->assertDatabaseCount('ride_pins', 0);
        $this->withToken($token)->putJson($url.'/pin', $pin)->assertNoContent();
        $this->withToken($leader)->deleteJson($url.'/members/'.$rider['member_id'])->assertNoContent();
        $this->assertDatabaseCount('ride_pins', 0);
        $this->putJson($url.'/pin', $pin)->assertNoContent();
        $this->postJson($url.'/end')->assertNoContent();
        $this->assertDatabaseCount('ride_pins', 0);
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
