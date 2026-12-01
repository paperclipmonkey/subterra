<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Catchment;
use App\Models\GaugeStatistic;
use App\Services\GaugeStatisticsService;
use Illuminate\Console\Command;
use Throwable;

/**
 * Builds the long-run distribution of every catchment gauge's readings from
 * the Environment Agency archive, so the weather page can say where today's
 * river level or rainfall sits against the last few years.
 *
 * Scheduled weekly, but it only recomputes a gauge whose statistics are
 * missing or more than a year old — so each gauge refreshes about once a
 * year, and one newly added to a catchment gets statistics within a week.
 */
class ComputeGaugeStatistics extends Command
{
    protected $signature = 'gauges:compute-statistics
        {--years=5 : Years of history to include}
        {--force : Recompute every gauge, not just missing or stale ones}
        {--gauge= : Only this gauge (an RLOI ID or rain station ID)}';

    protected $description = 'Compute the long-run distribution of each catchment gauge\'s river levels and rainfall';

    public function handle(GaugeStatisticsService $service): int
    {
        $years = filter_var($this->option('years'), FILTER_VALIDATE_INT);
        if ($years === false || $years < 1 || $years > 50) {
            $this->error('--years must be a whole number from 1 to 50.');

            return self::FAILURE;
        }

        $gauges = $this->gauges();
        if ($only = $this->option('gauge')) {
            $gauges = array_filter($gauges, fn ($g) => $g['ref'] === (string) $only);
        }

        $computed = 0;
        $skipped = 0;
        $failed = 0;

        foreach ($gauges as ['type' => $type, 'ref' => $ref, 'name' => $name]) {
            if (!$this->option('force') && !$service->isStale($service->find($type, $ref))) {
                ++$skipped;

                continue;
            }

            try {
                $statistic = $type === GaugeStatistic::TYPE_RIVER
                    ? $service->computeRiver($ref, $years)
                    : $service->computeRain($ref, $years);
            } catch (Throwable $e) {
                report($e);
                $this->warn("{$name} ({$type} {$ref}): {$e->getMessage()}");
                ++$failed;

                continue;
            }

            if ($statistic) {
                $this->info("{$name} ({$type} {$ref}): {$statistic->sample_count} samples, {$statistic->period_start->toDateString()} to {$statistic->period_end->toDateString()}");
                ++$computed;
            } else {
                $this->warn("{$name} ({$type} {$ref}): not enough history");
                ++$failed;
            }
        }

        $this->info("Computed {$computed}, up to date {$skipped}, failed {$failed}.");

        return $failed > 0 && $computed === 0 && $skipped === 0 ? self::FAILURE : self::SUCCESS;
    }

    /**
     * Every distinct gauge across all catchments.
     *
     * @return array<string, array{type: string, ref: string, name: string}>
     */
    private function gauges(): array
    {
        $gauges = [];

        foreach (Catchment::all() as $catchment) {
            foreach ($catchment->gauges ?? [] as $gauge) {
                $type = empty($gauge['type']) ? GaugeStatistic::TYPE_RIVER : $gauge['type'];
                $ref = $type === GaugeStatistic::TYPE_RIVER ? ($gauge['rloi_id'] ?? null) : ($gauge['station_id'] ?? null);
                if (empty($ref) || !in_array($type, [GaugeStatistic::TYPE_RIVER, GaugeStatistic::TYPE_RAIN], true)) {
                    continue;
                }

                $gauges["{$type}:{$ref}"] ??= ['type' => $type, 'ref' => (string) $ref, 'name' => $gauge['name'] ?? $ref];
            }
        }

        return $gauges;
    }
}
