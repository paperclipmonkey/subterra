<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    public function up(): void
    {
        Schema::create('usage_counters', function (Blueprint $table) {
            $table->id();
            $table->string('metric', 64);
            $table->date('date');
            // 0 = platform-wide; NULL would defeat the unique key the upsert relies on.
            $table->unsignedBigInteger('club_id')->default(0);
            $table->unsignedInteger('total')->default(0);

            $table->unique(['metric', 'date', 'club_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('usage_counters');
    }
};
