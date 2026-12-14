<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('prototype_runs', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->char('participant_token_hash', 64);
            $table->unsignedBigInteger('expires_at')->index();
            $table->json('destination')->nullable();
            $table->ulid('generation')->nullable();
            $table->char('upload_token_hash', 64)->nullable();
            $table->unsignedBigInteger('sharing_started_at')->nullable();
            $table->unsignedBigInteger('last_capture_at')->nullable();
            $table->json('location')->nullable();
            $table->unsignedBigInteger('location_expires_at')->nullable()->index();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('prototype_runs');
    }
};
