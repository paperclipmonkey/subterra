<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Models\Trip;
use App\Services\TripGaugeReadingsService;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class RecordTripGaugeReadings implements ShouldQueue, ShouldBeUnique
{
    use Queueable;

    public int $tries = 1;
    public int $timeout = 300;
    public bool $deleteWhenMissingModels = true;

    public function __construct(public Trip $trip)
    {
    }

    public function uniqueId(): string
    {
        return (string) $this->trip->id;
    }

    public function handle(TripGaugeReadingsService $service): void
    {
        $service->record($this->trip);
    }
}
