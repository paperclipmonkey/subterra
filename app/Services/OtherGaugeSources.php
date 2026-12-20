<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\GaugeStatistic;
use App\Services\EnvironmentAgency\EaClient;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Response;

/**
 * Gauges outside England, which the Environment Agency doesn't cover:
 *
 *  - nrw: a Natural Resources Wales river level, read from the JSON behind
 *    rivers-and-seas.naturalresources.wales (NRW's keyed API carries the same
 *    data). `parameter_id` is the station's river-level parameter and
 *    `station_id` the station, as in its page's URL.
 *  - thingspeak: one field of a public ThingSpeak channel, such as a club's
 *    in-cave water-level sensor. `channel_id` and `field` (1-8); `scale`
 *    turns its values into metres or millimetres (0.001 for a depth in mm).
 *
 * Readings come back in the same shape as RiverLevelService's and
 * RainfallService's, so the weather page, the cache warmer and trip
 * recording treat them like EA gauges. There is no archive to build
 * long-run statistics from, so these gauges have none.
 */
class OtherGaugeSources
{
    public const NRW = 'nrw';
    public const THINGSPEAK = 'thingspeak';

    private const NRW_URL = 'https://rivers-and-seas.naturalresources.wales';
    private const THINGSPEAK_URL = 'https://api.thingspeak.com';

    /** As for EA gauges: gauges:warm refreshes every 15 minutes. */
    private const READINGS_FRESH = 2 * 3600;

    /**
     * A river chart shows a day; rain totals need a week, and a little more,
     * since a gauge logging half-hourly may have nothing right at its start.
     */
    private const RIVER_WINDOW = 86400;
    private const RAIN_WINDOW = 7 * 86400 + 2 * 3600;

    /** ThingSpeak's most results per request. */
    private const THINGSPEAK_MAX = 8000;

    public function __construct(private readonly EaClient $client)
    {
    }

    /**
     * The latest river level, in RiverLevelService::getEnhancedReading()'s shape.
     *
     * @param array $gauge a Catchment::gaugeList() entry
     */
    public function river(array $gauge, bool $refresh = false): ?array
    {
        $readings = $this->readings($gauge, self::RIVER_WINDOW, $refresh);
        if (!$readings) {
            return null;
        }

        ['trend' => $trend, 'change' => $change, 'minutes' => $minutes] = RiverLevelService::trend($readings);

        return [
            'reading' => $readings,
            'latest_value' => $readings[0]['value'],
            'latest_time' => $readings[0]['dateTime'],
            'trend' => $trend,
            'trend_change' => $change,
            'trend_minutes' => $minutes,
            'state' => 'Normal',
            'metadata' => [],
        ];
    }

    /**
     * A week of rainfall totals, in RainfallService::getStationData()'s shape.
     *
     * @param array $gauge a Catchment::gaugeList() entry
     * @return array{readings: ?array, metadata: ?array}
     */
    public function rain(array $gauge, bool $refresh = false): array
    {
        return ['readings' => $this->readings($gauge, self::RAIN_WINDOW, $refresh) ?: null, 'metadata' => null];
    }

    /**
     * Readings in [from, until], oldest first, for trip recording.
     *
     * @param array $gauge a Catchment::gaugeList() entry
     * @return list<array{0: int, 1: float}> [timestamp, value]
     */
    public function series(array $gauge, CarbonImmutable $from, CarbonImmutable $until): array
    {
        $response = $this->client->get($this->url($gauge['gauge'], $from, $until), EaClient::PATIENT);
        if (!$response) {
            return [];
        }

        $points = array_map(
            fn (array $r) => [CarbonImmutable::parse($r['dateTime'])->timestamp, $r['value']],
            $this->parse($gauge['gauge'], $response)
        );
        $points = array_values(array_filter($points, fn ($p) => $p[0] >= $from->timestamp && $p[0] <= $until->timestamp));
        usort($points, fn ($a, $b) => $a[0] <=> $b[0]);

        return $points;
    }

    public function isWarming(array $gauge): bool
    {
        return $this->client->isWarming(self::key($gauge));
    }

    public function readingsFetchedAt(array $gauge): ?int
    {
        return $this->client->fetchedAt(self::key($gauge));
    }

    /** The gauge's own public page. */
    public static function pageUrl(array $config): ?string
    {
        return match ($config['source'] ?? null) {
            self::NRW => self::NRW_URL.'/Station/'.rawurlencode((string) ($config['station_id'] ?? '')),
            self::THINGSPEAK => 'https://thingspeak.com/channels/'.rawurlencode((string) $config['channel_id']),
            default => null,
        };
    }

    /**
     * The ref a gauge is known by in gauge readings and statistics, kept apart
     * from EA RLOI IDs and station IDs, which are bare numbers.
     */
    public static function ref(array $config): ?string
    {
        return match ($config['source'] ?? null) {
            self::NRW => empty($config['parameter_id']) ? null : 'nrw:'.$config['parameter_id'],
            self::THINGSPEAK => empty($config['channel_id']) || empty($config['field'])
                ? null
                : "thingspeak:{$config['channel_id']}:{$config['field']}",
            default => null,
        };
    }

    /** @return list<array{dateTime: string, value: float}> newest first */
    private function readings(array $gauge, int $window, bool $refresh): array
    {
        $until = CarbonImmutable::now('UTC');
        $values = $this->client->remember([
            'readings' => [
                'key' => self::key($gauge),
                'url' => $this->url($gauge['gauge'], $until->subSeconds($window), $until),
                'fresh' => $refresh ? 0 : self::READINGS_FRESH,
                'parse' => fn (Response $r) => array_reverse($this->parse($gauge['gauge'], $r)),
            ],
        ], $refresh ? EaClient::PATIENT : EaClient::INTERACTIVE);

        return $values['readings'] ?: [];
    }

    private function url(array $config, CarbonImmutable $from, CarbonImmutable $until): string
    {
        if (($config['source'] ?? null) === self::NRW) {
            return self::NRW_URL.'/graph/getdata?'.http_build_query([
                'parameterId' => $config['parameter_id'],
                'from' => $from->utc()->format('Y-m-d\TH:i:s\Z'),
                'to' => $until->utc()->format('Y-m-d\TH:i:s\Z'),
            ]);
        }

        return self::THINGSPEAK_URL.'/channels/'.rawurlencode((string) $config['channel_id']).'/fields/'.(int) $config['field'].'.json?'.http_build_query([
            'start' => $from->utc()->format('Y-m-d H:i:s'),
            'end' => $until->utc()->format('Y-m-d H:i:s'),
            'timezone' => 'Etc/UTC',
            'results' => self::THINGSPEAK_MAX,
        ]);
    }

    /** @return list<array{dateTime: string, value: float}> oldest first */
    private function parse(array $config, Response $response): array
    {
        $readings = [];

        if (($config['source'] ?? null) === self::NRW) {
            foreach ($response->json('data') ?? [] as $point) {
                if (is_numeric($point['y'] ?? null)) {
                    $readings[] = ['dateTime' => self::iso($point['x']), 'value' => (float) $point['y']];
                }
            }
        } else {
            $field = 'field'.(int) $config['field'];
            $scale = (float) ($config['scale'] ?? 1);
            // Each row carries only the fields its logger sent; the rest are null.
            foreach ($response->json('feeds') ?? [] as $row) {
                if (is_numeric($row[$field] ?? null)) {
                    $readings[] = ['dateTime' => self::iso($row['created_at']), 'value' => round((float) $row[$field] * $scale, 4)];
                }
            }
        }

        // The ThingSpeak channel for OFD has a few out-of-order rows.
        usort($readings, fn ($a, $b) => strcmp($a['dateTime'], $b['dateTime']));

        return $readings;
    }

    private static function iso(string $time): string
    {
        return CarbonImmutable::parse($time)->utc()->format('Y-m-d\TH:i:s\Z');
    }

    private static function key(array $gauge): string
    {
        $window = $gauge['type'] === GaugeStatistic::TYPE_RIVER ? 'day' : 'week';

        return "gauge_readings_{$window}_".str_replace(':', '_', $gauge['ref']);
    }
}
