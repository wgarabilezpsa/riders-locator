<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->boolean('can_lead_rides')->default(false);
        });

        Schema::create('personal_access_tokens', function (Blueprint $table): void {
            $table->id();
            $table->morphs('tokenable');
            $table->text('name');
            $table->string('token', 64)->unique();
            $table->text('abilities')->nullable();
            $table->timestamp('last_used_at')->nullable();
            $table->timestamp('expires_at')->nullable()->index();
            $table->timestamps();
        });

        Schema::create('rides', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignId('owner_id')->constrained('users')->cascadeOnDelete();
            $table->string('title', 120);
            $table->string('mode', 20);
            $table->string('status', 12);
            $table->unsignedBigInteger('created_at');
            $table->unsignedBigInteger('expires_at')->index();
            $table->unsignedBigInteger('closed_at')->nullable();
            $table->string('checkpoint_label', 120)->nullable();
            $table->string('checkpoint_address', 160)->nullable();
            $table->decimal('checkpoint_latitude', 9, 6)->nullable();
            $table->decimal('checkpoint_longitude', 9, 6)->nullable();
            $table->unsignedInteger('checkpoint_revision')->default(1);
            $table->ulid('sweep_member_id')->nullable();
        });

        Schema::create('ride_members', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('ride_id')->constrained('rides')->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('display_name', 80);
            $table->unsignedBigInteger('joined_at');
            $table->unsignedBigInteger('revoked_at')->nullable();
            $table->index(['ride_id', 'revoked_at']);
        });

        Schema::create('ride_invites', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('ride_id')->constrained('rides')->cascadeOnDelete();
            $table->char('code_hash', 64)->unique();
            $table->unsignedBigInteger('expires_at');
            $table->unsignedBigInteger('revoked_at')->nullable();
        });

        Schema::create('ride_credentials', function (Blueprint $table): void {
            $table->foreignUlid('member_id')->primary()->constrained('ride_members')->cascadeOnDelete();
            $table->char('token_hash', 64)->unique();
            $table->unsignedBigInteger('expires_at')->index();
            $table->unsignedBigInteger('revoked_at')->nullable();
        });

        Schema::create('ride_join_replays', function (Blueprint $table): void {
            $table->foreignUlid('invite_id')->constrained('ride_invites')->cascadeOnDelete();
            $table->foreignUlid('member_id')->constrained('ride_members')->cascadeOnDelete();
            $table->char('key_hash', 64);
            $table->char('fingerprint', 64);
            $table->text('encrypted_token')->nullable();
            $table->unsignedBigInteger('replay_until')->index();
            $table->primary(['invite_id', 'key_hash']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ride_join_replays');
        Schema::dropIfExists('ride_credentials');
        Schema::dropIfExists('ride_invites');
        Schema::dropIfExists('ride_members');
        Schema::dropIfExists('rides');
        Schema::dropIfExists('personal_access_tokens');
        Schema::table('users', fn (Blueprint $table) => $table->dropColumn('can_lead_rides'));
    }
};
