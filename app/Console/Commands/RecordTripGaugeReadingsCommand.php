<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Trip;
use App\Services\TripGaugeReadingsService;
use Illuminate\Console\Command;
use Throwable;

/**
 * Records gauge readings for trips in gauged catchments that don't have them:
 * older trips logged before readings were kept, and recent ones whose
 * readings the EA hadn't published when the trip was logged.
 */
class RecordTripGaugeReadingsCommand extends Command
{
    protected $signature = 'trips:record-gauge-readings
        {--days= : Only trips that started in the last N days}
        {--force : Re-record trips that already have readings}';

    protected $description = 'Record river levels and rainfall around past trips at their catchment gauges';

    public function handle(TripGaugeReadingsService $service): int
    {
        $days = $this->option('days');
        if ($days !== null && (filter_var($days, FILTER_VALIDATE_INT) === false || (int) $days < 1)) {
            $this->error('--days must be a whole number of 1 or more.');

            return self::FAILURE;
        }

        $recorded = 0;
        $incomplete = 0;

        Trip::query()
            ->whereHas('system', fn ($q) => $q->whereNotNull('catchment_id'))
            ->where('start_time', '<=', now())
            ->when(!$this->option('force'), fn ($q) => $q->whereDoesntHave('gaugeReadings'))
            ->when($days !== null, fn ($q) => $q->where('start_time', '>=', now()->subDays((int) $days)))
            ->with('system.catchment')
            ->chunkById(50, function ($trips) use ($service, &$recorded, &$incomplete) {
                foreach ($trips as $trip) {
                    try {
                        if ($service->record($trip)) {
                            ++$recorded;
                        } else {
                            ++$incomplete;
                        }
                    } catch (Throwable $e) {
                        report($e);
                        ++$incomplete;
                    }
                }
            });

        $this->info("Recorded {$recorded} trips, {$incomplete} incomplete.");

        return self::SUCCESS;
    }
}
