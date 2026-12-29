<?php

namespace Tests\Feature;

use App\Models\PrototypeRun;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class PrototypeRunTest extends TestCase
{
    use RefreshDatabase;

    private PrototypeRun $run;

    private string $participantToken;

    protected function setUp(): void
    {
        parent::setUp();

        config(['prototype.enabled' => true, 'rides.enabled' => false]);
        $this->freezeSecond();
        $this->participantToken = bin2hex(random_bytes(32));
        $this->run = PrototypeRun::create([
            'participant_token_hash' => hash('sha256', $this->participantToken),
            'expires_at' => now()->addMinutes(10)->getTimestampMs(),
        ]);
    }

    public function test_credentials_are_scoped_to_the_run_and_operation(): void
    {
        $session = $this->startSharing();
        $this->postJson($session['upload_endpoint'], [], $this->bearer($this->participantToken))->assertUnauthorized();
        $this->getJson($this->url('snapshot'), $this->bearer($session['upload_token']))->assertUnauthorized();

        $otherRun = PrototypeRun::create([
            'participant_token_hash' => hash('sha256', bin2hex(random_bytes(32))),
            'expires_at' => $this->run->expires_at,
        ]);
        $this->getJson('/api/v1/prototype/runs/'.$otherRun->id.'/snapshot', $this->bearer($this->participantToken))->assertUnauthorized();

        config(['prototype.enabled' => false]);
        $this->getJson($this->url('snapshot'), $this->bearer($this->participantToken))->assertNotFound();

        config(['prototype.enabled' => true, 'rides.enabled' => true]);
        $this->getJson($this->url('snapshot'), $this->bearer($this->participantToken))
            ->assertNotFound()->assertJsonPath('code', 'prototype_unavailable');
    }

    public function test_the_beacon_uses_capture_order_and_accepts_stationary_updates(): void
    {
        $session = $this->startSharing();
        $baseTime = now()->getTimestampMs();
        $this->upload($session, $baseTime)->assertNoContent();
        $this->travel(6)->seconds();
        $this->upload($session, $baseTime + 6_000)->assertNoContent();
        $this->upload($session, $baseTime + 6_000, 26)->assertNoContent();
        $this->upload($session, $baseTime + 1_000, 26)->assertNoContent();

        $this->getJson($this->url('snapshot'), $this->bearer($this->participantToken))
            ->assertOk()->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonPath('location.latitude', 25.033)
            ->assertJsonPath('location.captured_at', $baseTime + 6_000)
            ->assertJsonPath('location.expires_at', $baseTime + 306_000);
    }

    public function test_beacons_reject_ineligible_timestamps_and_invalid_values(): void
    {
        $session = $this->startSharing();
        $baseTime = now()->getTimestampMs();

        $this->upload($session, $baseTime + 5_001)->assertUnprocessable()->assertJsonPath('code', 'fix_outside_capture_window');
        $this->upload($session, $baseTime - 5_001)->assertUnprocessable()->assertJsonPath('code', 'fix_outside_capture_window');
        $this->upload($session, $baseTime, 91)->assertUnprocessable();
        $this->travel(31)->seconds();
        $this->upload($session, $baseTime)->assertUnprocessable()->assertJsonPath('code', 'fix_outside_capture_window');
        $this->assertNull($this->run->fresh()->location);
    }

    public function test_a_stop_cannot_stop_a_newer_generation_and_preserves_the_destination(): void
    {
        $headers = $this->bearer($this->participantToken);
        $this->putJson($this->url('destination'), ['label' => 'Test checkpoint', 'latitude' => 25, 'longitude' => 121], $headers)->assertOk();
        $first = $this->startSharing();
        $second = $this->startSharing();
        $time = now()->getTimestampMs();
        $this->upload($first, $time)->assertUnauthorized();
        $this->deleteJson($this->url('sharing').'?generation='.$first['generation'], [], $headers)->assertNoContent();
        $this->upload($second, $time)->assertNoContent();
        $this->deleteJson($this->url('sharing').'?generation='.$second['generation'], [], $headers)->assertNoContent();
        $this->upload($second, $time)->assertUnauthorized();

        $this->getJson($this->url('snapshot'), $headers)->assertOk()
            ->assertJsonPath('sharing', false)->assertJsonPath('location', null)
            ->assertJsonPath('destination.label', 'Test checkpoint');
    }

    public function test_reads_enforce_expiry_before_cleanup_and_purge_keeps_the_watermark(): void
    {
        $session = $this->startSharing();
        $time = now()->getTimestampMs();
        $this->upload($session, $time)->assertNoContent();

        $this->travel(5)->minutes();
        $headers = $this->bearer($this->participantToken);
        $this->assertNotNull($this->run->fresh()->location);
        $this->getJson($this->url('snapshot'), $headers)->assertOk()->assertJsonPath('location', null);
        $this->artisan('prototype:purge')->assertSuccessful();
        $this->assertNull($this->run->fresh()->location);
        $this->assertSame($time, $this->run->fresh()->last_capture_at);

        $this->travel(5)->minutes();
        $this->getJson($this->url('snapshot'), $headers)->assertGone()->assertExactJson(['code' => 'prototype_expired']);
        $this->upload($session, now()->getTimestampMs())->assertGone();
        $this->artisan('prototype:purge')->assertSuccessful();
        $this->assertModelMissing($this->run);
    }

    private function startSharing(): array
    {
        return $this->postJson($this->url('sharing'), [], $this->bearer($this->participantToken))
            ->assertCreated()->assertHeader('Cache-Control', 'no-store, private')->json();
    }

    private function upload(array $session, int $timestamp, float $latitude = 25.033): TestResponse
    {
        return $this->postJson($session['upload_endpoint'], [
            'latitude' => $latitude,
            'longitude' => 121.5654,
            'accuracy' => 9.2,
            'timestamp' => $timestamp,
        ], $this->bearer($session['upload_token']));
    }

    private function url(string $operation): string
    {
        return '/api/v1/prototype/runs/'.$this->run->id.'/'.$operation;
    }

    private function bearer(string $token): array
    {
        return ['Authorization' => 'Bearer '.$token];
    }
}
