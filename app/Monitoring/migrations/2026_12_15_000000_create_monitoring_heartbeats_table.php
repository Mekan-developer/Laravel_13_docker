<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('monitoring_heartbeats', function (Blueprint $table) {
            $table->string('component', 32)->primary();
            $table->timestampTz('first_beat_at', 6);
            $table->timestampTz('last_beat_at', 6);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('monitoring_heartbeats');
    }
};
