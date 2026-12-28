<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ride_pins', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('member_id')->unique()->constrained('ride_members')->cascadeOnDelete();
            $table->string('label', 120);
            $table->decimal('latitude', 9, 6);
            $table->decimal('longitude', 9, 6);
            $table->unsignedInteger('revision');
            $table->unsignedBigInteger('updated_at');
        });
        Schema::table('rides', function (Blueprint $table): void {
            $table->unsignedTinyInteger('current_stop')->nullable()->default(0)->change();
        });
    }

    public function down(): void
    {
        DB::table('rides')->whereNull('current_stop')->update(['current_stop' => 0]);
        Schema::table('rides', function (Blueprint $table): void {
            $table->unsignedTinyInteger('current_stop')->default(0)->change();
        });
        Schema::dropIfExists('ride_pins');
    }
};
