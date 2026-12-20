<?php

declare(strict_types=1);

namespace App\Services;

use App\Exceptions\NoGaugeHistory;
use App\Models\GaugeStatistic;
use App\Services\EnvironmentAgency\EaClient;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * Builds and reads the long-run distribution of a gauge's readings, so a live
 * value can be described as "higher than 80% of readings in the last five
 * years" rather than just a number.
 *
 * History comes from the Environment Agency Hydrology API, which holds the
 * quality-checked archive behind the flood-monitoring feed the live readings
 * come from:
 *  - river gauges: 15-minute instantaneous stage (level-i-900-m-qualified);
 *  - rain gauges: daily totals (rainfall-t-86400-mm-qualified), from which
 *    rolling seven-day totals are also derived.
 *
 * Shape of GaugeStatistic::$statistics — one "series" per comparable quantity
 * (river: `level`; rain: `daily` and `weekly`), each:
 *   samples      int
 *   mean         float
 *   percentiles  float[101]   p0..p100
 *   histogram    {edges: float[bins+1], counts: int[bins]}  (outliers clamp into the end bins)
 *   months       {1..12: {samples, percentiles, counts}}     same bin edges
 *   max / min    {value, date}
 * plus `dry_fraction` on the rain `daily` series.
 */
class GaugeStatisticsService
{
    public const DEFAULT_YEARS = 5;

    /** Statistics older than this are recomputed by the scheduled command. */
    public const REFRESH_AFTER_DAYS = 365;

    private const HYDROLOGY_URL = 'https://environment.data.gov.uk/hydrology/id';
    private const TIMEOUT = 120; // a year of 15-minute data is ~5 MB of CSV
    private const RETRY_TIMES = 2;
    private const RETRY_DELAY_MS = 2000;

    /** A year of 15-minute readings is at most 35,136 rows. */
    private const ROW_LIMIT = 50000;

    private const RIVER_BINS = 40;
    private const RAIN_BINS = 30;

    /** Fewer samples than this gives a distribution too thin to be useful. */
    private const MIN_SAMPLES = 100;

    /** The EA tipping-bucket gauges record in 0.2 mm steps; less is a dry day. */
    private const DRY_DAY_MM = 0.2;

    /** Readings the EA marks unusable. Estimated and Unchecked are always kept. */
    private const REJECTED_QUALITIES = ['Missing', 'Rejected'];

    /**
     * Suspect river levels are dropped: a stuck or spiking sensor would bend
     * the distribution. Suspect daily rain totals are kept, because the EA
     * flags whole months of ordinary-looking rainfall Suspect while QC is
     * pending, and dropping them throws away half the history.
     */
    private const SUSPECT = 'Suspect';

    public function __construct(private readonly RiverLevelService $riverLevelService)
    {
    }

    public function find(string $type, string $ref): ?GaugeStatistic
    {
        return GaugeStatistic::where('gauge_type', $type)->where('gauge_ref', $ref)->first();
    }

    public function isStale(?GaugeStatistic $statistic): bool
    {
        return $statistic === null
            || $statistic->computed_at->lt(now()->subDays(self::REFRESH_AFTER_DAYS));
    }

    /**
     * Compute and store the level distribution of a river gauge.
     *
     * @throws RuntimeException when the history can't be fetched
     */
    public function computeRiver(string $rloiId, int $years = self::DEFAULT_YEARS, ?CarbonImmutable $until = null): ?GaugeStatistic
    {
        $stationRef = $this->riverLevelService->resolveStationReference($rloiId, EaClient::PATIENT);
        if (!$stationRef) {
            throw new RuntimeException("Could not resolve RLOI ID {$rloiId} to a station");
        }

        $measure = $this->findMeasure($stationRef, 'level-i-900-m-qualified');
        if (!$measure) {
            throw new NoGaugeHistory("Station {$stationRef} has no 15-minute level history");
        }

        [$from, $until] = $this->period($years, $until);

        $values = [];
        $months = [];
        $max = null;
        $min = null;

        foreach ($this->yearlyChunks($from, $until) as [$start, $end]) {
            foreach ($this->fetchReadings($measure, $start, $end, keepSuspect: false) as [$dateTime, $value]) {
                $values[] = $value;
                $months[] = (int) substr($dateTime, 5, 2);
                if ($max === null || $value > $max['value']) {
                    $max = ['value' => $value, 'date' => $dateTime];
                }
                if ($min === null || $value < $min['value']) {
                    $min = ['value' => $value, 'date' => $dateTime];
                }
            }
        }

        if (count($values) < self::MIN_SAMPLES) {
            Log::warning('Gauge statistics: too little river history', ['rloi_id' => $rloiId, 'samples' => count($values)]);

            return null;
        }

        // Bin the central 99% so a single flood doesn't squash everything else
        // into one bar; the extremes fall into the end bins.
        $sorted = $values;
        sort($sorted);
        $lo = floor(self::quantile($sorted, 0.005) * 100) / 100;
        $hi = ceil(self::quantile($sorted, 0.995) * 100) / 100;
        if ($hi - $lo < 0.05) {
            $hi = $lo + 0.05;
        }

        $level = self::summarise($values, $months, self::edges($lo, $hi, self::RIVER_BINS), 3);
        $level['max'] = $max;
        $level['min'] = $min;

        return $this->store(GaugeStatistic::TYPE_RIVER, $rloiId, $from, $until, count($values), [
            'unit' => 'm',
            'source' => $measure,
            'level' => $level,
        ]);
    }

    /**
     * Compute and store the daily and seven-day rainfall distributions of a rain gauge.
     *
     * @throws RuntimeException when the history can't be fetched
     */
    public function computeRain(string $stationId, int $years = self::DEFAULT_YEARS, ?CarbonImmutable $until = null): ?GaugeStatistic
    {
        $measure = $this->findMeasure($stationId, 'rainfall-t-86400-mm-qualified');
        if (!$measure) {
            throw new NoGaugeHistory("Station {$stationId} has no daily rainfall history");
        }

        [$from, $until] = $this->period($years, $until);

        /** @var array<string, float> $daily date => total */
        $daily = [];
        foreach ($this->yearlyChunks($from, $until) as [$start, $end]) {
            foreach ($this->fetchReadings($measure, $start, $end, keepSuspect: true) as [$dateTime, $value]) {
                $daily[substr($dateTime, 0, 10)] = $value;
            }
        }
        ksort($daily);

        if (count($daily) < self::MIN_SAMPLES) {
            Log::warning('Gauge statistics: too little rainfall history', ['station_id' => $stationId, 'samples' => count($daily)]);

            return null;
        }

        $dailyValues = array_values($daily);
        $dailyMonths = array_map(fn ($d) => (int) substr($d, 5, 2), array_keys($daily));

        // Rolling seven-day totals, only over weeks with no missing day.
        $weeklyValues = [];
        $weeklyMonths = [];
        $weeklyMax = null;
        foreach (array_keys($daily) as $date) {
            $sum = 0.0;
            $day = CarbonImmutable::parse($date);
            for ($i = 0; $i < 7; ++$i) {
                $key = $day->subDays($i)->toDateString();
                if (!array_key_exists($key, $daily)) {
                    continue 2;
                }
                $sum += $daily[$key];
            }
            $weeklyValues[] = $sum;
            $weeklyMonths[] = (int) substr($date, 5, 2);
            if ($weeklyMax === null || $sum > $weeklyMax['value']) {
                $weeklyMax = ['value' => round($sum, 1), 'date' => $date];
            }
        }

        $dailyMaxDate = array_search(max($dailyValues), $daily, true);
        $dailySummary = self::summarise($dailyValues, $dailyMonths, self::rainEdges($dailyValues), 1);
        $dailySummary['max'] = ['value' => max($dailyValues), 'date' => $dailyMaxDate];
        $dailySummary['dry_fraction'] = round(
            count(array_filter($dailyValues, fn ($v) => $v < self::DRY_DAY_MM)) / count($dailyValues),
            3
        );

        $statistics = [
            'unit' => 'mm',
            'source' => $measure,
            'daily' => $dailySummary,
            'weekly' => null,
        ];

        if (count($weeklyValues) >= self::MIN_SAMPLES) {
            $statistics['weekly'] = self::summarise($weeklyValues, $weeklyMonths, self::rainEdges($weeklyValues), 1);
            $statistics['weekly']['max'] = $weeklyMax;
        }

        return $this->store(GaugeStatistic::TYPE_RAIN, $stationId, $from, $until, count($dailyValues), $statistics);
    }

    /**
     * Where a current value sits in one series of a gauge's distribution, over
     * the whole year and within the current calendar month. Null when the
     * series wasn't computed.
     */
    public static function contextFor(GaugeStatistic $statistic, string $series, ?float $value, CarbonInterface $at): ?array
    {
        $summary = $statistic->statistics[$series] ?? null;
        if (!$summary) {
            return null;
        }

        $month = (int) $at->month;
        $monthly = $summary['months'][$month] ?? $summary['months'][(string) $month] ?? null;
        $percentiles = $summary['percentiles'];

        return [
            'value' => $value,
            'percentile' => $value === null ? null : self::percentileOf($value, $percentiles),
            'median' => $percentiles[50],
            'p10' => $percentiles[10],
            'p90' => $percentiles[90],
            'samples' => $summary['samples'],
            'max' => $summary['max'] ?? null,
            'dry_fraction' => $summary['dry_fraction'] ?? null,
            'month' => $month,
            'month_percentile' => ($value === null || !$monthly) ? null : self::percentileOf($value, $monthly['percentiles']),
            'month_median' => $monthly['percentiles'][50] ?? null,
            'month_samples' => $monthly['samples'] ?? 0,
            'histogram' => [
                'edges' => $summary['histogram']['edges'],
                'counts' => $summary['histogram']['counts'],
                'month_counts' => $monthly['counts'] ?? null,
            ],
        ];
    }

    /**
     * The share of the distribution (0–100) below a value, read from its
     * percentiles. Where the value equals a run of percentiles (lots of dry
     * days at 0 mm, say) it takes the middle of that run.
     *
     * @param float[] $percentiles p0..p100
     */
    public static function percentileOf(float $value, array $percentiles): float
    {
        $last = count($percentiles) - 1;
        if ($value < $percentiles[0]) {
            return 0.0;
        }
        if ($value > $percentiles[$last]) {
            return 100.0;
        }

        $first = null;
        $lastMatch = null;
        foreach ($percentiles as $i => $p) {
            if ($p == $value) {
                $first ??= $i;
                $lastMatch = $i;
            }
        }
        if ($first !== null) {
            return round(($first + $lastMatch) / 2 * 100 / $last, 1);
        }

        for ($i = 1; $i <= $last; ++$i) {
            if ($percentiles[$i] > $value) {
                $below = $percentiles[$i - 1];
                $fraction = ($value - $below) / ($percentiles[$i] - $below);

                return round(($i - 1 + $fraction) * 100 / $last, 1);
            }
        }

        return 100.0;
    }

    /**
     * @param float[] $values
     * @param int[] $months calendar month of each value
     * @param float[] $edges
     */
    private static function summarise(array $values, array $months, array $edges, int $precision): array
    {
        $byMonth = [];
        foreach ($values as $i => $v) {
            $byMonth[$months[$i]][] = $v;
        }

        $monthly = [];
        for ($m = 1; $m <= 12; ++$m) {
            $mv = $byMonth[$m] ?? [];
            sort($mv);
            $monthly[$m] = [
                'samples' => count($mv),
                'percentiles' => $mv ? self::percentiles($mv, $precision) : null,
                'counts' => self::histogram($mv, $edges),
            ];
        }

        $sorted = $values;
        sort($sorted);

        return [
            'samples' => count($values),
            'mean' => round(array_sum($values) / count($values), $precision + 1),
            'percentiles' => self::percentiles($sorted, $precision),
            'histogram' => ['edges' => $edges, 'counts' => self::histogram($values, $edges)],
            'months' => $monthly,
        ];
    }

    /**
     * @param float[] $sorted ascending
     * @return float[] p0..p100
     */
    private static function percentiles(array $sorted, int $precision): array
    {
        $out = [];
        for ($p = 0; $p <= 100; ++$p) {
            $out[] = round(self::quantile($sorted, $p / 100), $precision);
        }

        return $out;
    }

    /** Linear-interpolated quantile of an ascending list. */
    private static function quantile(array $sorted, float $q): float
    {
        $pos = $q * (count($sorted) - 1);
        $lower = (int) floor($pos);
        $upper = (int) ceil($pos);

        return $sorted[$lower] + ($sorted[$upper] - $sorted[$lower]) * ($pos - $lower);
    }

    /** @return float[] */
    private static function edges(float $lo, float $hi, int $bins): array
    {
        $width = ($hi - $lo) / $bins;
        $edges = [];
        for ($i = 0; $i <= $bins; ++$i) {
            $edges[] = round($lo + $i * $width, 4);
        }

        return $edges;
    }

    /**
     * Rain bins start at 0 and run to the 99th percentile rounded up to a whole
     * millimetre, so the rare deluge lands in the last bin.
     *
     * @return float[]
     */
    private static function rainEdges(array $values): array
    {
        $sorted = $values;
        sort($sorted);
        $hi = max(1.0, ceil(self::quantile($sorted, 0.99)));

        return self::edges(0.0, $hi, self::RAIN_BINS);
    }

    /**
     * @return int[]
     */
    private static function histogram(array $values, array $edges): array
    {
        $bins = count($edges) - 1;
        $counts = array_fill(0, $bins, 0);
        $lo = $edges[0];
        $width = ($edges[$bins] - $lo) / $bins;

        foreach ($values as $v) {
            $i = (int) floor(($v - $lo) / $width);
            ++$counts[max(0, min($bins - 1, $i))];
        }

        return $counts;
    }

    /** @return array{0: CarbonImmutable, 1: CarbonImmutable} [from, until) */
    private function period(int $years, ?CarbonImmutable $until): array
    {
        $until ??= CarbonImmutable::today();

        return [$until->subYears(max(1, $years)), $until];
    }

    /** @return iterable<array{0: CarbonImmutable, 1: CarbonImmutable}> */
    private function yearlyChunks(CarbonImmutable $from, CarbonImmutable $until): iterable
    {
        for ($start = $from; $start->lt($until); $start = $start->addYear()) {
            $end = $start->addYear();
            yield [$start, $end->gt($until) ? $until : $end];
        }
    }

    /**
     * Find a Hydrology API measure on the station with this reference whose id
     * ends in the given suffix. The station is looked up by reference rather
     * than RLOI ID, which the API matches loosely (RLOI 3059 also returns a
     * gauge 50 miles away).
     */
    public function findMeasure(string $stationReference, string $suffix): ?string
    {
        $response = Http::timeout(self::TIMEOUT)
            ->retry(self::RETRY_TIMES, self::RETRY_DELAY_MS, throw: false)
            ->get(self::HYDROLOGY_URL.'/stations', ['stationReference' => $stationReference]);

        if (!$response->successful()) {
            throw new RuntimeException("Hydrology station lookup failed for {$stationReference}: HTTP {$response->status()}");
        }

        foreach ($response->json('items') ?? [] as $station) {
            if ((string) ($station['stationReference'] ?? '') !== $stationReference) {
                continue;
            }
            foreach ($station['measures'] ?? [] as $measure) {
                $id = $measure['@id'] ?? '';
                if (str_ends_with($id, '-'.$suffix)) {
                    return substr($id, strrpos($id, '/') + 1);
                }
            }
        }

        return null;
    }

    /**
     * Readings of a measure in [start, end), as CSV — a third the size of JSON.
     *
     * @return iterable<array{0: string, 1: float}> [dateTime, value]
     */
    public function fetchReadings(string $measure, CarbonImmutable $start, CarbonImmutable $end, bool $keepSuspect): iterable
    {
        $response = Http::timeout(self::TIMEOUT)
            ->retry(self::RETRY_TIMES, self::RETRY_DELAY_MS, throw: false)
            ->get(self::HYDROLOGY_URL."/measures/{$measure}/readings.csv", [
                'mineq-date' => $start->toDateString(),
                'max-date' => $end->toDateString(),
                '_limit' => self::ROW_LIMIT,
            ]);

        if (!$response->successful()) {
            throw new RuntimeException("Hydrology readings fetch failed for {$measure}: HTTP {$response->status()}");
        }

        $lines = preg_split('/\r?\n/', trim($response->body()));
        $header = str_getcsv(array_shift($lines) ?? '', escape: '');
        $col = array_flip($header);
        if (!isset($col['dateTime'], $col['value'])) {
            throw new RuntimeException("Unexpected readings CSV header for {$measure}");
        }
        $qualityCol = $col['quality'] ?? null;

        foreach ($lines as $line) {
            if ($line === '') {
                continue;
            }
            $row = str_getcsv($line, escape: '');
            $value = $row[$col['value']] ?? '';
            if ($value === '' || !is_numeric($value)) {
                continue;
            }
            $quality = $qualityCol !== null ? ($row[$qualityCol] ?? '') : '';
            if (in_array($quality, self::REJECTED_QUALITIES, true) || (!$keepSuspect && $quality === self::SUSPECT)) {
                continue;
            }

            yield [$row[$col['dateTime']], (float) $value];
        }
    }

    private function store(string $type, string $ref, CarbonImmutable $from, CarbonImmutable $until, int $samples, array $statistics): GaugeStatistic
    {
        return GaugeStatistic::updateOrCreate(
            ['gauge_type' => $type, 'gauge_ref' => $ref],
            [
                'period_start' => $from->toDateString(),
                'period_end' => $until->subDay()->toDateString(),
                'sample_count' => $samples,
                'statistics' => $statistics,
                'computed_at' => now(),
            ]
        );
    }
}
