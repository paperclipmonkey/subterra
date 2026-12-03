<?php

declare(strict_types=1);

namespace App\Services;

use App\Services\EnvironmentAgency\EaClient;
use Illuminate\Http\Client\Response;

class RiverLevelService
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
    private const METADATA_FRESH = 86400; // typical ranges and records rarely change
    private const STATION_FRESH = 30 * 86400; // RLOI ID to station reference never changes

    /** Look this far back to judge which way the river is going. */
    private const TREND_WINDOW_MINUTES = 60;

    /**
     * A change smaller than this over the trend window counts as steady, so
     * millimetre jitter between 15-minute readings doesn't flip the arrow.
     */
    private const TREND_THRESHOLD_M = 0.005;

    /**
     * Get enhanced reading for a catchment gauge.
     * Includes trend, state, and normal range.
     *
     * A page view (the default) answers from the cache and waits only briefly
     * on the EA; with $refresh, as gauges:warm does, it fetches fresh readings
     * and waits out the EA's slow first response.
     *
     * @param string $rloiId The RLOI ID (e.g. 3059)
     * @param bool $refresh fetch fresh readings even if some are cached
     * @return array|null The latest reading and station details; null when
     *                    there are none yet (see isWarming()) or at all
     */
    public function getEnhancedReading(string $rloiId, bool $refresh = false): ?array
    {
        $mode = $refresh ? EaClient::PATIENT : EaClient::INTERACTIVE;
        $stationRef = $this->resolveStationReference($rloiId, $mode);

        if (!$stationRef) {
            return null;
        }

        ['readings' => $readings, 'metadata' => $metadata] = $this->fetchReadingsAndMetadata($stationRef, $mode, $refresh);

        if (empty($readings)) {
            return null;
        }

        $latest = $readings[0];
        ['trend' => $trend, 'change' => $change, 'minutes' => $minutes] = self::trend($readings);

        // Determine State
        $state = 'Normal';
        $low = $metadata['typicalRangeLow'] ?? null;
        $high = $metadata['typicalRangeHigh'] ?? null;

        if ($low !== null && $high !== null) {
            if ($latest['value'] < $low) {
                $state = 'Low';
            } elseif ($latest['value'] > $high) {
                $state = 'High';
            }
        }

        return [
            'reading' => $readings,
            'latest_value' => $latest['value'],
            'latest_time' => $latest['dateTime'],
            'trend' => $trend,
            'trend_change' => $change,
            'trend_minutes' => $minutes,
            'state' => $state,
            'metadata' => $metadata,
        ];
    }

    /**
     * Which way the level is going: the change from the reading about an hour
     * before the latest (or the oldest reading, if there's less history).
     *
     * @param array $readings newest first
     * @return array{trend: string, change: ?float, minutes: ?int}
     */
    public static function trend(array $readings): array
    {
        $latest = $readings[0] ?? null;
        if (!$latest || count($readings) < 2) {
            return ['trend' => 'Steady', 'change' => null, 'minutes' => null];
        }

        $latestAt = strtotime($latest['dateTime']);
        $reference = $readings[count($readings) - 1];
        foreach (array_slice($readings, 1) as $reading) {
            if (strtotime($reading['dateTime']) <= $latestAt - self::TREND_WINDOW_MINUTES * 60) {
                $reference = $reading;
                break;
            }
        }

        $change = round((float) $latest['value'] - (float) $reference['value'], 3);
        $minutes = (int) round(($latestAt - strtotime($reference['dateTime'])) / 60);

        $trend = 'Steady';
        if ($change >= self::TREND_THRESHOLD_M) {
            $trend = 'Rising';
        } elseif ($change <= -self::TREND_THRESHOLD_M) {
            $trend = 'Falling';
        }

        return ['trend' => $trend, 'change' => $change, 'minutes' => $minutes];
    }

    /**
     * Whether a gauge has no readings yet only because the EA is still
     * building its first answer, so the page should ask again shortly.
     */
    public function isWarming(string $rloiId): bool
    {
        if ($this->ea->isWarming(self::stationKey($rloiId))) {
            return true;
        }

        $stationRef = $this->cachedStationReference($rloiId);

        return $stationRef !== null && $this->ea->isWarming(self::readingsKey($stationRef));
    }

    /** When the gauge's readings were last fetched, or null if never. */
    public function readingsFetchedAt(string $rloiId): ?int
    {
        $stationRef = $this->cachedStationReference($rloiId);

        return $stationRef ? $this->ea->fetchedAt(self::readingsKey($stationRef)) : null;
    }

    /**
     * Readings and station metadata, from the cache where it's fresh enough,
     * fetching the rest together.
     *
     * @return array{readings: array, metadata: array}
     */
    private function fetchReadingsAndMetadata(string $stationRef, string $mode, bool $refresh): array
    {
        $values = $this->ea->remember([
            'readings' => [
                'key' => self::readingsKey($stationRef),
                'url' => self::BASE_URL."/stations/{$stationRef}/readings?_limit=100&_sorted",
                'fresh' => $refresh ? 0 : self::READINGS_FRESH,
                'parse' => fn (Response $r) => $this->parseReadings($r),
            ],
            'metadata' => [
                'key' => "river_level_metadata_{$stationRef}",
                'url' => self::BASE_URL."/stations/{$stationRef}/stageScale",
                'fresh' => self::METADATA_FRESH,
                'parse' => fn (Response $r) => $this->parseMetadata($r),
                'cache_empty' => true, // many stations have no stage scale
            ],
        ], $mode);

        return ['readings' => $values['readings'] ?: [], 'metadata' => $values['metadata'] ?: []];
    }

    private function parseReadings(Response $response): array
    {
        return $response->json()['items'] ?? [];
    }

    private function parseMetadata(Response $response): array
    {
        $items = $response->json()['items'] ?? [];

        return array_filter([
            'typicalRangeLow' => $items['typicalRangeLow'] ?? null,
            'typicalRangeHigh' => $items['typicalRangeHigh'] ?? null,
            'minOnRecord' => $items['minOnRecord']['value'] ?? null,
            'minOnRecordDate' => $items['minOnRecord']['dateTime'] ?? null,
            'maxOnRecord' => $items['maxOnRecord']['value'] ?? null,
            'maxOnRecordDate' => $items['maxOnRecord']['dateTime'] ?? null,
            'highestRecent' => $items['highestRecent']['value'] ?? null,
            'highestRecentDate' => $items['highestRecent']['dateTime'] ?? null,
        ], fn ($v) => $v !== null);
    }

    /**
     * Resolve RLOI ID to Station Reference.
     *
     * @param string $mode EaClient::INTERACTIVE or EaClient::PATIENT
     */
    public function resolveStationReference(string $rloiId, string $mode = EaClient::INTERACTIVE): ?string
    {
        $ref = $this->ea->remember([
            'ref' => [
                'key' => self::stationKey($rloiId),
                'url' => self::BASE_URL.'/stations?RLOIid='.urlencode($rloiId),
                'fresh' => self::STATION_FRESH,
                'parse' => fn (Response $r) => ($r->json()['items'][0]['stationReference'] ?? null) ?: null,
            ],
        ], $mode)['ref'];

        return $ref ? (string) $ref : null;
    }

    private function cachedStationReference(string $rloiId): ?string
    {
        $ref = $this->ea->cached(self::stationKey($rloiId));

        return $ref ? (string) $ref : null;
    }

    private static function stationKey(string $rloiId): string
    {
        return "river_level_station_ref_{$rloiId}";
    }

    private static function readingsKey(string $stationRef): string
    {
        return "river_level_readings_{$stationRef}";
    }
}
