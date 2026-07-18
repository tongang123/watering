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
        Schema::create('watering_states', function (Blueprint $table) {
            $table->id();
            $table->integer('moisture')->default(0);
            $table->boolean('is_raining')->default(false);
            $table->boolean('tank_empty')->default(false);
            $table->string('pump_state')->default('OFF');
            $table->string('manual_override')->default('AUTO'); // "AUTO", "ON", "OFF"
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('watering_states');
    }
};
