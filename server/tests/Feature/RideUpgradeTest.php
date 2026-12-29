<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

class RideUpgradeTest extends TestCase
{
    use DatabaseMigrations;

    public function test_pre_enrollment_room_keeps_its_capacity_and_membership(): void
    {
        $steps = DB::table('migrations')->where('migration', '>=', '2026_12_29_000000_create_pilot_devices')->count();
        $this->artisan('migrate:rollback', ['--step' => $steps])->assertSuccessful();
        $this->assertFalse(Schema::hasTable('pilot_devices'));
        $this->assertFalse(Schema::hasColumn('rides', 'capacity'));

        $leader = User::factory()->create();
        $id = (string) Str::ulid();
        $now = now()->getTimestampMs();
        DB::table('rides')->insert([
            'id' => $id, 'owner_id' => $leader->id, 'title' => 'Upgrade fixture', 'mode' => 'motorcycle',
            'status' => 'lobby', 'created_at' => $now, 'expires_at' => $now + 600_000,
        ]);
        DB::table('ride_members')->insert([
            'id' => (string) Str::ulid(), 'ride_id' => $id, 'user_id' => $leader->id,
            'display_name' => 'Leader', 'joined_at' => $now,
        ]);

        config(['rides.capacity' => 50]);
        $this->artisan('migrate')->assertSuccessful();
        $this->assertDatabaseCount('pilot_devices', 0);
        $this->assertDatabaseHas('rides', ['id' => $id, 'capacity' => 20]);
        $this->assertDatabaseHas('ride_members', ['ride_id' => $id, 'user_id' => $leader->id]);
    }
}
