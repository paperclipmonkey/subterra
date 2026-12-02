<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    /**
     * River levels and rainfall at each of a trip's catchment gauges around
     * the time of the trip, so a trip can later be compared with today.
     */
    public function up(): void
    {
        Schema::create('trip_gauge_readings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('trip_id')->constrained()->cascadeOnDelete();
            $table->string('gauge_type', 10);
            $table->string('gauge_ref', 50);
            $table->string('gauge_name');
            $table->json('readings');
            $table->timestamps();

            $table->unique(['trip_id', 'gauge_type', 'gauge_ref']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('trip_gauge_readings');
    }
};
