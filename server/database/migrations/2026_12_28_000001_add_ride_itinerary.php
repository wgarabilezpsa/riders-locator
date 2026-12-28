<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('rides', function (Blueprint $table): void {
            $table->json('stops')->nullable();
            $table->unsignedTinyInteger('current_stop')->default(0);
        });
    }

    public function down(): void
    {
        Schema::table('rides', fn (Blueprint $table) => $table->dropColumn(['stops', 'current_stop']));
    }
};
