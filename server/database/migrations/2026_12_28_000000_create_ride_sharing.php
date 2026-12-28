<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ride_sharing_sessions', function (Blueprint $table): void {
            $table->foreignUlid('member_id')->primary()->constrained('ride_members')->cascadeOnDelete();
            $table->foreignId('leader_token_id')->nullable()->constrained('personal_access_tokens')->cascadeOnDelete();
            $table->ulid('generation')->unique();
            $table->char('upload_token_hash', 64)->unique();
            $table->unsignedBigInteger('sharing_started_at');
            $table->unsignedBigInteger('expires_at')->index();
            $table->unsignedBigInteger('last_capture_at')->nullable();
        });

        Schema::create('latest_locations', function (Blueprint $table): void {
            $table->foreignUlid('member_id')->primary()->constrained('ride_sharing_sessions', 'member_id')->cascadeOnDelete();
            $table->decimal('latitude', 9, 6);
            $table->decimal('longitude', 9, 6);
            $table->double('accuracy');
            $table->unsignedBigInteger('captured_at');
            $table->unsignedBigInteger('received_at');
            $table->unsignedBigInteger('expires_at')->index();
        });

        Schema::create('ride_sharing_replays', function (Blueprint $table): void {
            $table->foreignUlid('member_id')->constrained('ride_members')->cascadeOnDelete();
            $table->foreignId('leader_token_id')->nullable()->constrained('personal_access_tokens')->cascadeOnDelete();
            $table->char('key_hash', 64);
            $table->ulid('generation');
            $table->text('encrypted_token')->nullable();
            $table->unsignedBigInteger('replay_until')->index();
            $table->primary(['member_id', 'key_hash']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ride_sharing_replays');
        Schema::dropIfExists('latest_locations');
        Schema::dropIfExists('ride_sharing_sessions');
    }
};
