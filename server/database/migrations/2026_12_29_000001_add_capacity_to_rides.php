<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('rides', function (Blueprint $table): void {
            // Existing rooms retain the limit in effect when they were created.
            $table->unsignedTinyInteger('capacity')->default(20);
        });
    }

    public function down(): void
    {
        Schema::table('rides', fn (Blueprint $table) => $table->dropColumn('capacity'));
    }
};
