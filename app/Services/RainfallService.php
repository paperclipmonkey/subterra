<?php

declare(strict_types=1);

namespace App\Services;

use App\Services\EnvironmentAgency\EaClient;
use Illuminate\Http\Client\Response;

class RainfallService
{
    public function __construct(private readonly EaClient $ea)
    {
    }

    private const BASE_URL = 'https://environment.data.gov.uk/flood-monitoring/id';

    /*
     * How long a page view uses cached data without asking the EA again.
     * gauges:warm refreshes readings every 15 minutes, so a page normally
     * never fetches; these only matter when that job is failing.
     */
    private const READINGS_FRESH = 2 * 3600;
    private const METADATA_FRESH = 86400;

    /** Seven days of 15-minute readings (672), with a little slack. */
    private const READINGS_LIMIT = 700;

    /**
     * Readings and station metadata, from the cache where it's fresh enough,
     * fetching the rest together. A page view (the default) waits only
     * briefly on the EA; with $refresh, as gauges:warm does, it fetches fresh
     * readings and waits out the EA's slow first response.
     *
     * @return array{readings: ?array, metadata: ?array}
     */
    public function getStationData(string $stationId, bool $refresh = false): array
    {
        // Seven days of readings, so rainfall over the past week can be
        // compared with the gauge's history as well as the last 24 hours.
        $values = $this->ea->remember([
            'readings' => [
                'key' => self::readingsKey($stationId),
                'url' => self::BASE_URL."/stations/{$stationId}/readings?_limit=".self::READINGS_LIMIT.'&_sorted',
                'fresh' => $refresh ? 0 : self::READINGS_FRESH,
                'parse' => fn (Response $r) => $this->parseReadings($r),
            ],
            'metadata' => [
                'key' => "rainfall_metadata_{$stationId}",
                'url' => self::BASE_URL."/stations/{$stationId}",
                'fresh' => self::METADATA_FRESH,
                'parse' => fn (Response $r) => $this->parseMetadata($r, $stationId),
            ],
        ], $refresh ? EaClient::PATIENT : EaClient::INTERACTIVE);

        return ['readings' => $values['readings'] ?: null, 'metadata' => $values['metadata'] ?: null];
    }

    /**
     * Whether a gauge has no readings yet only because the EA is still
     * building its first answer, so the page should ask again shortly.
     */
    public function isWarming(string $stationId): bool
    {
        return $this->ea->isWarming(self::readingsKey($stationId));
    }

    /** When the gauge's readings were last fetched, or null if never. */
    public function readingsFetchedAt(string $stationId): ?int
    {
        return $this->ea->fetchedAt(self::readingsKey($stationId));
    }

    private static function readingsKey(string $stationId): string
    {
        return "rainfall_readings_7d_{$stationId}";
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

    private function parseReadings(Response $response): array
    {
        return array_map(fn ($item) => [
            'dateTime' => $item['dateTime'],
            'value' => $item['value'],
            'measure' => $item['measure'] ?? '',
        ], $response->json()['items'] ?? []);
    }

    private function parseMetadata(Response $response, string $stationId): array
    {
        $items = $response->json()['items'] ?? [];

        return [
            'label' => $items['label'] ?? $stationId,
            'lat' => $items['lat'] ?? null,
            'long' => $items['long'] ?? null,
            'measures' => $items['measures'] ?? [],
        ];
    }
}
