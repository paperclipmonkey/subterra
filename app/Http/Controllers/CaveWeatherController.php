<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\Cave;
use App\Models\GaugeStatistic;
use App\Policies\CavePolicy;
use App\Services\GaugeStatisticsService;
use App\Services\RainfallService;
use App\Services\RiverLevelService;
use App\Services\WeatherService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

class CaveWeatherController extends Controller
{
    public function __construct(
        private readonly WeatherService $weatherService,
        private readonly RiverLevelService $riverLevelService,
        private readonly RainfallService $rainfallService,
        private readonly GaugeStatisticsService $gaugeStatistics
    ) {
    }

    /**
     * Get current weather forecast for a cave.
     */
    public function forecast(Request $request, Cave $cave): JsonResponse
    {
        // admin_only sites (e.g. coal mines) must not be discoverable here.
        abort_unless(app(CavePolicy::class)->view($request->user(), $cave), 404);

        if (!$cave->location_lat || !$cave->location_lng) {
            return response()->json([
                'error' => 'Cave location coordinates not available',
            ], 404);
        }

        $forecast = $this->weatherService->getForecast(
            $cave->location_lat,
            $cave->location_lng
        );

        if (!$forecast) {
            return response()->json([
                'error' => 'Unable to fetch weather data',
            ], 503);
        }

        // Fetch River Levels and Rain Gauges
        $riverLevels = [];
        $rainGauges = [];
        // Gauges with no readings yet only because the EA was slow to build
        // its first answer: the page asks again shortly, when it'll be ready.
        $pendingGauges = [];
        $cave->load('system.catchment');

        if ($cave->system && $cave->system->catchment && !empty($cave->system->catchment->gauges)) {
            foreach ($cave->system->catchment->gauges as $gauge) {
                // River Gauges
                if (empty($gauge['type']) || $gauge['type'] === 'river') {
                    if (!empty($gauge['rloi_id'])) {
                        $enhancedData = $this->riverLevelService->getEnhancedReading($gauge['rloi_id']);
                        if ($enhancedData) {
                            $riverLevels[] = [
                                'name' => $gauge['name'],
                                'rloi_id' => $gauge['rloi_id'],
                                'type' => 'river',
                                'reading' => $enhancedData['reading'],
                                'latest_value' => $enhancedData['latest_value'],
                                'latest_time' => $enhancedData['latest_time'],
                                'trend' => $enhancedData['trend'],
                                'trend_change' => $enhancedData['trend_change'] ?? null,
                                'trend_minutes' => $enhancedData['trend_minutes'] ?? null,
                                'state' => $enhancedData['state'],
                                'metadata' => $enhancedData['metadata'],
                                'statistics' => $this->riverStatistics(
                                    (string) $gauge['rloi_id'],
                                    (float) $enhancedData['latest_value'],
                                    $enhancedData['latest_time']
                                ),
                            ];
                        } elseif ($this->riverLevelService->isWarming((string) $gauge['rloi_id'])) {
                            $pendingGauges[] = ['type' => 'river', 'name' => $gauge['name'], 'ref' => (string) $gauge['rloi_id']];
                        }
                    }
                }
                // Rain Gauges
                elseif ($gauge['type'] === 'rain' && !empty($gauge['station_id'])) {
                    ['readings' => $readings, 'metadata' => $metadata] = $this->rainfallService->getStationData($gauge['station_id']);

                    if ($readings) {
                        $totals = RainfallService::summarise($readings);
                        $rainGauges[] = [
                            'name' => $gauge['name'],
                            'station_id' => $gauge['station_id'],
                            'type' => 'rain',
                            // The chart shows the last day; the week only feeds the totals.
                            'readings' => RainfallService::lastDay($readings),
                            'metadata' => $metadata,
                            'totals' => $totals,
                            'statistics' => $this->rainStatistics((string) $gauge['station_id'], $totals),
                        ];
                    } elseif ($this->rainfallService->isWarming((string) $gauge['station_id'])) {
                        $pendingGauges[] = ['type' => 'rain', 'name' => $gauge['name'], 'ref' => (string) $gauge['station_id']];
                    }
                }
            }
        }

        return response()->json([
            'data' => [
                'cave_name' => $cave->name,
                // The forecast is computed from the entrance location, but the exact
                // coordinates follow CaveResource's gate: approved-club members only.
                'latitude' => $request->user()?->hasApprovedClub() ? $cave->location_lat : null,
                'longitude' => $request->user()?->hasApprovedClub() ? $cave->location_lng : null,
                'currently' => $forecast['currently'] ?? null,
                'hourly' => $forecast['hourly'] ?? null,
                'daily' => $forecast['daily'] ?? null,
                'river_levels' => $riverLevels,
                'rain_gauges' => $rainGauges,
                'pending_gauges' => $pendingGauges,
            ],
        ]);
    }

    /**
     * Where the current level sits in the gauge's long-run distribution, or
     * null until `gauges:compute-statistics` has run for it.
     */
    private function riverStatistics(string $rloiId, float $latestValue, ?string $latestTime): ?array
    {
        $statistic = $this->gaugeStatistics->find(GaugeStatistic::TYPE_RIVER, $rloiId);
        if (!$statistic) {
            return null;
        }

        $at = $latestTime ? Carbon::parse($latestTime) : now();

        return [
            ...$statistic->period(),
            'level' => GaugeStatisticsService::contextFor($statistic, 'level', $latestValue, $at),
        ];
    }

    /**
     * How the last 24 hours and 7 days of rain compare with the gauge's daily
     * and rolling-weekly totals.
     */
    private function rainStatistics(string $stationId, array $totals): ?array
    {
        $statistic = $this->gaugeStatistics->find(GaugeStatistic::TYPE_RAIN, $stationId);
        if (!$statistic) {
            return null;
        }

        $at = $totals['latest_time'] ? Carbon::parse($totals['latest_time']) : now();

        return [
            ...$statistic->period(),
            'daily' => GaugeStatisticsService::contextFor($statistic, 'daily', $totals['last_24h_mm'], $at),
            'weekly' => GaugeStatisticsService::contextFor($statistic, 'weekly', $totals['last_7d_mm'], $at),
        ];
    }

    /**
     * Get historic rain data for a cave (last 7 days).
     */
    public function historic(Request $request, Cave $cave): JsonResponse
    {
        abort_unless(app(CavePolicy::class)->view($request->user(), $cave), 404);

        if (!$cave->location_lat || !$cave->location_lng) {
            return response()->json([
                'error' => 'Cave location coordinates not available',
            ], 404);
        }

        $historicData = $this->weatherService->getHistoricRain(
            $cave->location_lat,
            $cave->location_lng,
            includeTodaySoFar: true
        );

        if (!$historicData) {
            return response()->json([
                'error' => 'Unable to fetch historic weather data',
            ], 503);
        }

        return response()->json([
            'data' => $historicData,
        ]);
    }
}
