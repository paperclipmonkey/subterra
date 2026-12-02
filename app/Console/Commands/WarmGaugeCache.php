<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Catchment;
use App\Models\GaugeStatistic;
use App\Services\RainfallService;
use App\Services\RiverLevelService;
use Illuminate\Console\Command;
use Throwable;

/**
 * Fetches every catchment gauge's latest readings into the cache, so the
 * weather page never waits on the slow Environment Agency API.
 */
class WarmGaugeCache extends Command
{
    protected $signature = 'gauges:warm';

    protected $description = 'Refresh the cached river and rain gauge readings for every catchment';

    public function handle(RiverLevelService $rivers, RainfallService $rain): int
    {
        $warmed = 0;
        $failed = 0;

        foreach (Catchment::allGauges() as ['type' => $type, 'ref' => $ref, 'name' => $name]) {
            try {
                $ok = $type === GaugeStatistic::TYPE_RIVER
                    ? $rivers->getEnhancedReading($ref, refresh: true) !== null
                    : !empty($rain->getStationData($ref, refresh: true)['readings']);
            } catch (Throwable $e) {
                report($e);
                $ok = false;
            }

            if ($ok) {
                ++$warmed;
            } else {
                $this->warn("{$name} ({$type} {$ref}): no readings");
                ++$failed;
            }
        }

        $this->info("Warmed {$warmed}, failed {$failed}.");

        return self::SUCCESS;
    }
}
