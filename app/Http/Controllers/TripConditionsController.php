<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\Catchment;
use App\Models\GaugeStatistic;
use App\Models\Trip;
use App\Models\TripGaugeReading;
use App\Services\GaugeStatisticsService;
use App\Services\OtherGaugeSources;
use App\Services\RainfallService;
use App\Services\RiverLevelService;
use Illuminate\Http\JsonResponse;

/**
 * River levels and rainfall around a trip, with where they sit in each gauge's
 * long-run distribution and what the gauge reads now.
 */
class TripConditionsController extends Controller
{
    public function __construct(
        private readonly GaugeStatisticsService $statistics,
        private readonly RiverLevelService $rivers,
        private readonly RainfallService $rain,
        private readonly OtherGaugeSources $others,
    ) {
    }

    public function show(Trip $trip): JsonResponse
    {
        abort_unless(Trip::visibleTo(auth()->user())->whereKey($trip->id)->exists(), 404, 'Trip not found');

        $gauges = $trip->gaugeReadings()
            ->orderByRaw('CASE WHEN gauge_type = ? THEN 0 ELSE 1 END', [GaugeStatistic::TYPE_RIVER])
            ->orderBy('gauge_name')
            ->get()
            ->map(fn (TripGaugeReading $reading) => $reading->gauge_type === GaugeStatistic::TYPE_RIVER
                ? $this->river($trip, $reading)
                : $this->rainGauge($trip, $reading));

        return response()->json(['data' => [
            'start_time' => $trip->start_time,
            'end_time' => $trip->end_time,
            'gauges' => $gauges->values(),
        ]]);
    }

    private function river(Trip $trip, TripGaugeReading $reading): array
    {
        $readings = $reading->readings;
        $statistic = $this->statistics->find(GaugeStatistic::TYPE_RIVER, $reading->gauge_ref);
        $gauge = $this->gauge($trip, $reading);
        $now = match (true) {
            $gauge !== null => $this->others->river($gauge),
            self::isEaRef($reading->gauge_ref) => $this->rivers->getEnhancedReading($reading->gauge_ref),
            default => null,
        };

        return [
            ...$this->base($reading),
            'statistics' => $statistic ? [
                ...$statistic->period(),
                'level' => GaugeStatisticsService::contextFor($statistic, 'level', $readings['entry']['value'] ?? null, $trip->start_time),
            ] : null,
            'now' => $now ? [
                'value' => $now['latest_value'],
                'time' => $now['latest_time'],
                'trend' => $now['trend'],
            ] : null,
        ];
    }

    private function rainGauge(Trip $trip, TripGaugeReading $reading): array
    {
        $readings = $reading->readings;
        $statistic = $this->statistics->find(GaugeStatistic::TYPE_RAIN, $reading->gauge_ref);
        $gauge = $this->gauge($trip, $reading);
        $now = match (true) {
            $gauge !== null => $this->others->rain($gauge)['readings'],
            self::isEaRef($reading->gauge_ref) => $this->rain->getReadings($reading->gauge_ref),
            default => null,
        };
        $totals = $now ? RainfallService::summarise($now) : null;

        return [
            ...$this->base($reading),
            'statistics' => $statistic ? [
                ...$statistic->period(),
                'daily' => GaugeStatisticsService::contextFor($statistic, 'daily', $readings['before_24h'] ?? null, $trip->start_time),
                'weekly' => GaugeStatisticsService::contextFor($statistic, 'weekly', $readings['before_7d'] ?? null, $trip->start_time),
            ] : null,
            'now' => $totals ? [
                'last_24h_mm' => $totals['last_24h_mm'],
                'last_7d_mm' => $totals['last_7d_mm'],
                'time' => $totals['latest_time'],
            ] : null,
        ];
    }

    /** The reading's gauge, if it is one of the catchment's non-EA gauges. */
    private function gauge(Trip $trip, TripGaugeReading $reading): ?array
    {
        $gauge = $trip->system?->catchment?->gaugeList()["{$reading->gauge_type}:{$reading->gauge_ref}"] ?? null;

        return $gauge && $gauge['source'] !== Catchment::SOURCE_EA ? $gauge : null;
    }

    /** EA refs are bare RLOI or station IDs; other sources' are prefixed ("nrw:152"). */
    private static function isEaRef(string $ref): bool
    {
        return !str_contains($ref, ':');
    }

    private function base(TripGaugeReading $reading): array
    {
        return [
            'type' => $reading->gauge_type,
            'ref' => $reading->gauge_ref,
            'name' => $reading->gauge_name,
            'readings' => $reading->readings,
            'recorded_at' => $reading->updated_at?->toIso8601String(),
        ];
    }
}
