<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Catchment;
use App\Models\GaugeStatistic;
use App\Models\Trip;
use App\Models\TripGaugeReading;
use App\Services\EnvironmentAgency\EaClient;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Records the river levels and rainfall at a trip's catchment gauges around
 * the time of the trip.
 *
 * Shape of TripGaugeReading::$readings:
 *  - river: entry, exit, peak, low ({time, value} or null; peak and low are
 *    while underground) and series ([time, value] pairs, 15-minute, from
 *    three hours before entry to three hours after exit);
 *  - rain: before_24h, before_7d and during (mm totals, null where the
 *    gauge's readings don't cover the period).
 *
 * EA readings come from the flood-monitoring API, which only holds about the
 * last four weeks, and otherwise from the Hydrology archive; other gauges'
 * from OtherGaugeSources.
 */
class TripGaugeReadingsService
{
    private const FLOOD_MONITORING_URL = 'https://environment.data.gov.uk/flood-monitoring/id';
    private const FLOOD_MONITORING_DAYS = 27;

    private const RIVER_MARGIN = 3 * 3600;
    private const NEAREST_WITHIN = 3600;
    private const SLACK = 1800;

    private const HYDROLOGY_RIVER = 'level-i-900-m-qualified';
    private const HYDROLOGY_RAIN = 'rainfall-t-900-mm-qualified';

    public function __construct(
        private readonly RiverLevelService $rivers,
        private readonly GaugeStatisticsService $statistics,
        private readonly EaClient $ea,
        private readonly OtherGaugeSources $others,
    ) {
    }

    /**
     * Record every gauge in the trip's catchment, replacing what was there.
     *
     * @return bool whether every gauge was recorded
     */
    public function record(Trip $trip): bool
    {
        // start_time is optional on a trip. With no time there is nothing to
        // look up, and any readings kept from an earlier time no longer apply.
        if ($trip->start_time === null) {
            $trip->gaugeReadings()->get()->each->delete();

            return true;
        }

        $gauges = $trip->system?->catchment?->gaugeList() ?? [];
        $start = CarbonImmutable::instance($trip->start_time)->utc();
        $end = $trip->end_time ? CarbonImmutable::instance($trip->end_time)->utc() : null;
        if ($end?->lt($start)) {
            $end = null;
        }

        $kept = [];
        $complete = true;

        foreach ($gauges as $key => $gauge) {
            ['type' => $type, 'ref' => $ref, 'name' => $name] = $gauge;
            try {
                $readings = $type === GaugeStatistic::TYPE_RIVER
                    ? $this->river($gauge, $start, $end)
                    : $this->rain($gauge, $start, $end);
            } catch (Throwable $e) {
                report($e);
                $readings = null;
            }

            if ($readings === null) {
                $complete = false;

                continue;
            }

            TripGaugeReading::updateOrCreate(
                ['trip_id' => $trip->id, 'gauge_type' => $type, 'gauge_ref' => $ref],
                ['gauge_name' => $name, 'readings' => $readings]
            );
            $kept[] = $key;
        }

        // Gauges dropped from the catchment, or with nothing for the trip's new times.
        $trip->gaugeReadings()->get()
            ->reject(fn (TripGaugeReading $r) => in_array("{$r->gauge_type}:{$r->gauge_ref}", $kept, true))
            ->each->delete();

        return $complete;
    }

    private function river(array $gauge, CarbonImmutable $start, ?CarbonImmutable $end): ?array
    {
        $exitAt = $end ?? $start;
        $series = $this->series($gauge, $start->subSeconds(self::RIVER_MARGIN), $exitAt->addSeconds(self::RIVER_MARGIN));

        $entry = self::nearest($series, $start->timestamp);
        if ($entry === null) {
            return null;
        }

        $during = array_values(array_filter($series, fn ($p) => $p[0] >= $start->timestamp && $p[0] <= $exitAt->timestamp)) ?: [$entry];
        $peak = $during[0];
        $low = $during[0];
        foreach ($during as $point) {
            if ($point[1] > $peak[1]) {
                $peak = $point;
            }
            if ($point[1] < $low[1]) {
                $low = $point;
            }
        }

        $exit = $end ? self::nearest($series, $end->timestamp) : null;

        return [
            'entry' => self::point($entry),
            'exit' => $exit ? self::point($exit) : null,
            'peak' => self::point($peak),
            'low' => self::point($low),
            'series' => array_map(fn ($p) => [self::time($p[0]), round($p[1], 3)], $series),
        ];
    }

    private function rain(array $gauge, CarbonImmutable $start, ?CarbonImmutable $end): ?array
    {
        $at = $start->timestamp;
        $exitAt = ($end ?? $start)->timestamp;
        $series = $this->series($gauge, $start->subDays(7), $end ?? $start);
        if (!$series) {
            return null;
        }

        $first = $series[0][0];
        $last = $series[count($series) - 1][0];
        if ($first > $at - 86400 + self::SLACK || $last < $at - self::SLACK) {
            return null;
        }

        // Each reading is the total for the interval (15 minutes, at the EA) up to its time.
        $total = fn (int $from, int $to) => round(array_sum(array_map(
            fn ($p) => $p[1],
            array_filter($series, fn ($p) => $p[0] > $from && $p[0] <= $to)
        )), 1);

        return [
            'before_24h' => $total($at - 86400, $at),
            'before_7d' => $first <= $at - 7 * 86400 + self::SLACK ? $total($at - 7 * 86400, $at) : null,
            'during' => $last >= $exitAt - self::SLACK ? $total($at, $exitAt) : null,
        ];
    }

    /**
     * Readings in [from, until], oldest first.
     *
     * @return list<array{0: int, 1: float}> [timestamp, value]
     */
    private function series(array $gauge, CarbonImmutable $from, CarbonImmutable $until): array
    {
        if ($gauge['source'] !== Catchment::SOURCE_EA) {
            return $this->others->series($gauge, $from, $until);
        }

        ['type' => $type, 'ref' => $ref] = $gauge;
        $stationRef = $type === GaugeStatistic::TYPE_RIVER ? $this->rivers->resolveStationReference($ref, EaClient::PATIENT) : $ref;
        if (!$stationRef) {
            return [];
        }

        $points = [];
        if ($from->gt(now()->subDays(self::FLOOD_MONITORING_DAYS))) {
            $points = $this->floodMonitoring($type, $stationRef, $from, $until);
        }
        if (!$points) {
            $points = $this->hydrology($type, $stationRef, $from, $until);
        }

        $points = array_filter($points, fn ($p) => $p[0] >= $from->timestamp && $p[0] <= $until->timestamp);
        usort($points, fn ($a, $b) => $a[0] <=> $b[0]);

        return $points;
    }

    /** @return list<array{0: int, 1: float}> */
    private function floodMonitoring(string $type, string $stationRef, CarbonImmutable $from, CarbonImmutable $until): array
    {
        // A queued job, so it can wait out the EA's slow first answer for a
        // date range nobody has asked for before.
        $response = $this->ea->get(self::FLOOD_MONITORING_URL."/stations/{$stationRef}/readings?".http_build_query([
            'startdate' => $from->toDateString(),
            'enddate' => $until->toDateString(),
            '_limit' => 10000,
        ]), EaClient::PATIENT);

        if (!$response) {
            return [];
        }

        // A station can have several measures (level and flow, say); keep the one we chart.
        $byMeasure = [];
        $parameter = $type === GaugeStatistic::TYPE_RIVER ? '-level-' : '-rainfall-';
        foreach ($response->json('items') ?? [] as $item) {
            $measure = (string) ($item['measure'] ?? '');
            if (!str_contains($measure, $parameter) || !is_numeric($item['value'] ?? null)) {
                continue;
            }
            $byMeasure[$measure][] = [CarbonImmutable::parse($item['dateTime'])->timestamp, (float) $item['value']];
        }

        if (!$byMeasure) {
            return [];
        }

        $preferred = array_filter(array_keys($byMeasure), fn ($m) => str_contains($m, '-level-stage-'));
        if ($preferred) {
            return $byMeasure[reset($preferred)];
        }
        uasort($byMeasure, fn ($a, $b) => count($b) <=> count($a));

        return reset($byMeasure);
    }

    /** @return list<array{0: int, 1: float}> */
    private function hydrology(string $type, string $stationRef, CarbonImmutable $from, CarbonImmutable $until): array
    {
        $suffix = $type === GaugeStatistic::TYPE_RIVER ? self::HYDROLOGY_RIVER : self::HYDROLOGY_RAIN;
        $measure = Cache::remember(
            "hydrology_measure_{$stationRef}_{$suffix}",
            86400,
            fn () => $this->statistics->findMeasure($stationRef, $suffix)
        );
        if (!$measure) {
            return [];
        }

        $points = [];
        $readings = $this->statistics->fetchReadings(
            $measure,
            $from->startOfDay(),
            $until->addDay()->startOfDay(),
            keepSuspect: $type === GaugeStatistic::TYPE_RAIN
        );
        foreach ($readings as [$dateTime, $value]) {
            $points[] = [CarbonImmutable::parse($dateTime, 'UTC')->timestamp, $value];
        }

        return $points;
    }

    /** @param list<array{0: int, 1: float}> $series */
    private static function nearest(array $series, int $at): ?array
    {
        $best = null;
        foreach ($series as $point) {
            if (abs($point[0] - $at) <= self::NEAREST_WITHIN && ($best === null || abs($point[0] - $at) < abs($best[0] - $at))) {
                $best = $point;
            }
        }

        return $best;
    }

    private static function point(array $point): array
    {
        return ['time' => self::time($point[0]), 'value' => round($point[1], 3)];
    }

    private static function time(int $timestamp): string
    {
        return gmdate('Y-m-d\TH:i:s\Z', $timestamp);
    }
}
