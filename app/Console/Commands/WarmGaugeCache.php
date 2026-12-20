<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Catchment;
use App\Models\GaugeStatistic;
use App\Services\OtherGaugeSources;
use App\Services\RainfallService;
use App\Services\RiverLevelService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Fetches every catchment gauge's latest readings into the cache, so the
 * weather page never waits on the slow Environment Agency API (or NRW's, or
 * ThingSpeak's).
 *
 * The EA often takes longer than we'll wait to build a first answer, and
 * sometimes drops out for a while, so a gauge failing on one run isn't worth
 * an alert: the page keeps showing its last readings. Only a gauge with no
 * fresh readings for ALERT_AFTER is logged as an error, and then no more
 * than once per REALERT_AFTER.
 */
class WarmGaugeCache extends Command
{
    protected $signature = 'gauges:warm';

    protected $description = 'Refresh the cached river and rain gauge readings for every catchment';

    public const ALERT_AFTER = 3 * 3600;

    public const REALERT_AFTER = 6 * 3600;

    public function handle(RiverLevelService $rivers, RainfallService $rain, OtherGaugeSources $others): int
    {
        $warmed = 0;
        $failed = 0;

        foreach (Catchment::allGauges() as $gauge) {
            ['type' => $type, 'ref' => $ref, 'name' => $name] = $gauge;
            $started = now()->timestamp;
            try {
                // Success means fresh readings: on a failed fetch the services
                // fall back to what's cached, which would hide an outage.
                if ($gauge['source'] !== Catchment::SOURCE_EA) {
                    $type === GaugeStatistic::TYPE_RIVER ? $others->river($gauge, refresh: true) : $others->rain($gauge, refresh: true);
                    $ok = $others->readingsFetchedAt($gauge) >= $started;
                } elseif ($type === GaugeStatistic::TYPE_RIVER) {
                    $rivers->getEnhancedReading($ref, refresh: true);
                    $ok = $rivers->readingsFetchedAt($ref) >= $started;
                } else {
                    $rain->getStationData($ref, refresh: true);
                    $ok = $rain->readingsFetchedAt($ref) >= $started;
                }
            } catch (Throwable $e) {
                // Not the gauge's API being slow (that's handled below it): a bug.
                report($e);
                $ok = false;
            }

            if ($ok) {
                $this->recovered($type, $ref);
                ++$warmed;
            } else {
                $this->warn("{$name} ({$type} {$ref}): no readings");
                $this->failing($type, $ref, $name);
                ++$failed;
            }
        }

        $this->info("Warmed {$warmed}, failed {$failed}.");

        return self::SUCCESS;
    }

    private function failing(string $type, string $ref, string $name): void
    {
        $key = self::failingKey($type, $ref);
        $since = Cache::get($key);
        if (!$since) {
            Cache::put($key, $since = now()->timestamp, 7 * 86400);
        }

        $hours = (now()->timestamp - $since) / 3600;
        if ($hours * 3600 < self::ALERT_AFTER || !Cache::add("{$key}:alerted", true, self::REALERT_AFTER)) {
            return;
        }

        Log::error('Gauge has had no fresh readings for '.floor($hours).' hours', [
            'gauge' => $name,
            'type' => $type,
            'ref' => $ref,
            'failing_since' => date(DATE_ATOM, (int) $since),
        ]);
    }

    private function recovered(string $type, string $ref): void
    {
        $key = self::failingKey($type, $ref);
        Cache::forget($key);
        Cache::forget("{$key}:alerted");
    }

    private static function failingKey(string $type, string $ref): string
    {
        return "gauges_warm_failing_{$type}_{$ref}";
    }
}
