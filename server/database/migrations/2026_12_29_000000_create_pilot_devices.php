<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pilot_devices', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->char('code_hash', 64)->unique();
            $table->char('device_hash', 64)->nullable()->unique();
            $table->unsignedBigInteger('expires_at')->index();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pilot_devices');
    }
};
