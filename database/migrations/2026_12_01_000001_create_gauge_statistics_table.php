<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    /**
     * Long-run distributions of river levels and rainfall per gauge, so a live
     * reading can be put in context ("higher than 80% of readings"). They are
     * computed from years of Environment Agency history by
     * `gauges:compute-statistics` and refreshed about once a year.
     */
    public function up(): void
    {
        Schema::create('gauge_statistics', function (Blueprint $table) {
            $table->id();
            // 'river' (keyed by RLOI ID) or 'rain' (keyed by EA station ID),
            // matching the catchment's gauges JSON.
            $table->string('gauge_type', 10);
            $table->string('gauge_ref', 50);
            $table->date('period_start');
            $table->date('period_end');
            $table->unsignedInteger('sample_count');
            $table->json('statistics');
            $table->timestamp('computed_at');
            $table->timestamps();

            $table->unique(['gauge_type', 'gauge_ref']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('gauge_statistics');
    }
};
