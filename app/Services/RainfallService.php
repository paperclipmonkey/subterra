<?php

declare(strict_types=1);

namespace App\Services;

use Exception;
use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class RainfallService
{
    private const BASE_URL = 'https://environment.data.gov.uk/flood-monitoring/id';
    // gauges:warm refreshes this every 15 minutes, so it never goes cold.
    private const CACHE_TTL = 1800;
    private const METADATA_CACHE_TTL = 86400; // 24h
    private const TIMEOUT = 20; // EA flood-monitoring API is slow for non-hot data, especially on first hit
    private const RETRY_TIMES = 1;
    private const RETRY_DELAY_MS = 500;

    /** Seven days of 15-minute readings (672), with a little slack. */
    private const READINGS_LIMIT = 700;

    /**
     * Fetch readings and station metadata concurrently, hitting only the
     * endpoints whose cached value is missing (or the readings regardless, on
     * refresh).
     *
     * @return array{readings: ?array, metadata: ?array}
     */
    public function getStationData(string $stationId, bool $refresh = false): array
    {
        // Seven days of readings, so rainfall over the past week can be
        // compared with the gauge's history as well as the last 24 hours.
        $readingsKey = "rainfall_readings_7d_{$stationId}";
        $metadataKey = "rainfall_metadata_{$stationId}";

        $readings = Cache::get($readingsKey);
        $metadata = Cache::get($metadataKey);

        $needReadings = $refresh || empty($readings);
        $needMetadata = $metadata === null;

        if (!$needReadings && !$needMetadata) {
            return ['readings' => $readings, 'metadata' => $metadata];
        }

        try {
            $responses = Http::pool(function (Pool $pool) use ($stationId, $needReadings, $needMetadata) {
                $requests = [];
                if ($needReadings) {
                    $requests[] = $pool->as('readings')->timeout(self::TIMEOUT)
                        ->retry(self::RETRY_TIMES, self::RETRY_DELAY_MS)
                        ->get(self::BASE_URL."/stations/{$stationId}/readings?_limit=".self::READINGS_LIMIT.'&_sorted');
                }
                if ($needMetadata) {
                    $requests[] = $pool->as('metadata')->timeout(self::TIMEOUT)
                        ->retry(self::RETRY_TIMES, self::RETRY_DELAY_MS)
                        ->get(self::BASE_URL."/stations/{$stationId}");
                }

                return $requests;
            });
        } catch (Exception $e) {
            Log::error('Rainfall Service fetch exception', ['message' => $e->getMessage(), 'station' => $stationId]);

            return ['readings' => $readings, 'metadata' => $metadata];
        }

        if ($needReadings) {
            $fetched = $this->parseReadings($responses['readings'] ?? null, $stationId);
            // Don't cache a failed/empty fetch, so a transient timeout doesn't
            // blank the gauge for the whole cache window.
            if (!empty($fetched)) {
                Cache::put($readingsKey, $fetched, self::CACHE_TTL);
                $readings = $fetched;
            }
        }

        if ($needMetadata) {
            $fetched = $this->parseMetadata($responses['metadata'] ?? null, $stationId);
            if ($fetched !== null) {
                Cache::put($metadataKey, $fetched, self::METADATA_CACHE_TTL);
                $metadata = $fetched;
            }
        }

        return ['readings' => $readings, 'metadata' => $metadata];
    }

    /**
     * Get readings for a rainfall station.
     *
     * @param string $stationId The Station ID (e.g. 52201)
     */
    public function getReadings(string $stationId): ?array
    {
        return $this->getStationData($stationId)['readings'];
    }

    /**
     * Totals over the last hour, day and week, and how long since it last
     * rained, measured back from the latest reading (not the clock, so an
     * offline gauge reports what it last saw rather than zeros).
     *
     * @param array $readings 15-minute totals, newest first
     * @return array{latest_time: ?string, last_hour_mm: float, previous_hour_mm: float, last_24h_mm: float, last_7d_mm: ?float, hours_since_rain: ?float}
     */
    public static function summarise(array $readings): array
    {
        if (empty($readings)) {
            return [
                'latest_time' => null,
                'last_hour_mm' => 0.0,
                'previous_hour_mm' => 0.0,
                'last_24h_mm' => 0.0,
                'last_7d_mm' => null,
                'hours_since_rain' => null,
            ];
        }

        $anchor = strtotime($readings[0]['dateTime']);
        $totals = ['hour' => 0.0, 'previous_hour' => 0.0, 'day' => 0.0, 'week' => 0.0];
        $hoursSinceRain = null;
        $oldest = $anchor;

        foreach ($readings as $reading) {
            $t = strtotime($reading['dateTime']);
            $value = (float) $reading['value'];
            $age = $anchor - $t;
            $oldest = min($oldest, $t);

            if ($age < 3600) {
                $totals['hour'] += $value;
            } elseif ($age < 7200) {
                $totals['previous_hour'] += $value;
            }
            if ($age < 86400) {
                $totals['day'] += $value;
            }
            if ($age < 7 * 86400) {
                $totals['week'] += $value;
            }
            if ($hoursSinceRain === null && $value > 0) {
                $hoursSinceRain = round($age / 3600, 1);
            }
        }

        // Each reading is the total for the 15 minutes before it, so the week
        // is covered once the oldest reading is 6 days 23¾ hours back.
        $hasWeek = $anchor - $oldest >= 7 * 86400 - 900;

        return [
            'latest_time' => $readings[0]['dateTime'],
            'last_hour_mm' => round($totals['hour'], 1),
            'previous_hour_mm' => round($totals['previous_hour'], 1),
            'last_24h_mm' => round($totals['day'], 1),
            'last_7d_mm' => $hasWeek ? round($totals['week'], 1) : null,
            'hours_since_rain' => $hoursSinceRain,
        ];
    }

    /**
     * The readings from the 24 hours up to the latest one.
     *
     * @param array $readings newest first
     */
    public static function lastDay(array $readings): array
    {
        if (empty($readings)) {
            return [];
        }

        $anchor = strtotime($readings[0]['dateTime']);

        return array_values(array_filter(
            $readings,
            fn ($r) => $anchor - strtotime($r['dateTime']) < 86400
        ));
    }

    /**
     * A pooled request that times out comes back as a Throwable, not a Response.
     *
     * @param Response|\Throwable|null $response
     */
    private function parseReadings($response, string $stationId): ?array
    {
        if ($response instanceof Response) {
            if (!$response->successful()) {
                return null;
            }

            $items = $response->json()['items'] ?? [];

            return array_map(function ($item) {
                return [
                    'dateTime' => $item['dateTime'],
                    'value' => $item['value'],
                    'measure' => $item['measure'] ?? '',
                ];
            }, $items);
        }

        if ($response instanceof \Throwable) {
            Log::error('Rainfall Service readings exception', ['message' => $response->getMessage(), 'station' => $stationId]);
        }

        return null;
    }

    /**
     * @param Response|\Throwable|null $response
     */
    private function parseMetadata($response, string $stationId): ?array
    {
        if ($response instanceof Response) {
            if (!$response->successful()) {
                return null;
            }

            $items = $response->json()['items'] ?? [];

            return [
                'label' => $items['label'] ?? $stationId,
                'lat' => $items['lat'] ?? null,
                'long' => $items['long'] ?? null,
                'measures' => $items['measures'] ?? [],
            ];
        }

        if ($response instanceof \Throwable) {
            Log::error('Rainfall Service metadata exception', ['message' => $response->getMessage(), 'station' => $stationId]);
        }

        return null;
    }
}
