<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Catchment;
use App\Models\Cave;
use App\Models\CaveSystem;
use App\Models\GaugeStatistic;
use App\Models\User;
use App\Services\GaugeStatisticsService;
use App\Services\RainfallService;
use App\Services\RiverLevelService;
use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Long-run river level and rainfall distributions, used to say where a live
 * reading sits against the last few years at that gauge.
 */
class GaugeStatisticsTest extends TestCase
{
    use RefreshDatabase;

    private const RIVER_MEASURE = 'abc-level-i-900-m-qualified';
    private const RAIN_MEASURE = 'def-rainfall-t-86400-mm-qualified';

    // -------------------------------------------------------------------------
    // Percentile lookup

    public static function percentileCases(): array
    {
        // p0..p100 = 0..100, so a value is its own percentile.
        $linear = range(0, 100);
        // Half the distribution at exactly zero (dry days), then 1..50.
        $dry = array_merge(array_fill(0, 51, 0), range(1, 50));

        return [
            'below the minimum' => [$linear, -5.0, 0.0],
            'above the maximum' => [$linear, 150.0, 100.0],
            'exact match' => [$linear, 42.0, 42.0],
            'between percentiles' => [$linear, 42.5, 42.5],
            'a run of ties takes its middle' => [$dry, 0.0, 25.0],
            'just above the ties' => [$dry, 1.0, 51.0],
        ];
    }

    #[Test]
    #[DataProvider('percentileCases')]
    public function it_places_a_value_within_the_percentiles(array $percentiles, float $value, float $expected): void
    {
        $this->assertEqualsWithDelta($expected, GaugeStatisticsService::percentileOf($value, $percentiles), 0.01);
    }

    // -------------------------------------------------------------------------
    // River statistics

    #[Test]
    public function it_computes_a_river_level_distribution_from_hydrology_history(): void
    {
        $this->fakeHydrology();

        $statistic = app(GaugeStatisticsService::class)
            ->computeRiver('3059', 1, CarbonImmutable::parse('2026-01-01'));

        $this->assertNotNull($statistic);
        $this->assertSame('river', $statistic->gauge_type);
        $this->assertSame('3059', $statistic->gauge_ref);
        $this->assertSame('2025-01-01', $statistic->period_start->toDateString());
        $this->assertSame('2025-12-31', $statistic->period_end->toDateString());
        // Four readings a day; the suspect and blank rows are dropped.
        $this->assertSame(365 * 4, $statistic->sample_count);

        $level = $statistic->statistics['level'];
        $this->assertSame('m', $statistic->statistics['unit']);
        $this->assertSame(self::RIVER_MEASURE, $statistic->statistics['source']);
        $this->assertCount(101, $level['percentiles']);
        $this->assertCount(40, $level['histogram']['counts']);
        $this->assertCount(41, $level['histogram']['edges']);
        $this->assertSame(365 * 4, array_sum($level['histogram']['counts']));

        // The 2.5 m flood is the maximum; the suspect 99 m reading is ignored.
        $this->assertEqualsWithDelta(2.5, $level['max']['value'], 0.0001);
        $this->assertSame('2025-07-04T06:00:00', $level['max']['date']);

        // January runs high, the rest of the year low.
        $this->assertEqualsWithDelta(0.45, $level['percentiles'][50], 0.02);
        $this->assertEqualsWithDelta(1.045, $level['months'][1]['percentiles'][50], 0.01);
        $this->assertSame(31 * 4, $level['months'][1]['samples']);
        $this->assertSame(31 * 4, array_sum($level['months'][1]['counts']));
    }

    #[Test]
    public function the_same_level_reads_differently_against_the_whole_year_and_its_month(): void
    {
        $this->fakeHydrology();
        $statistic = app(GaugeStatisticsService::class)
            ->computeRiver('3059', 1, CarbonImmutable::parse('2026-01-01'));

        // 1.0 m is high for the year but low for January.
        $context = GaugeStatisticsService::contextFor($statistic, 'level', 1.0, CarbonImmutable::parse('2026-01-15'));

        $this->assertGreaterThan(90, $context['percentile']);
        $this->assertLessThan(10, $context['month_percentile']);
        $this->assertSame(1, $context['month']);
        $this->assertCount(40, $context['histogram']['month_counts']);
        $this->assertSame(31 * 4, $context['month_samples']);
    }

    #[Test]
    public function it_ignores_other_stations_the_hydrology_api_returns(): void
    {
        // Asked by RLOI ID the Hydrology API also returns unrelated stations,
        // so the station is looked up by reference and the reference checked.
        $this->fakeHydrology(extraStation: true);

        app(GaugeStatisticsService::class)->computeRiver('3059', 1, CarbonImmutable::parse('2026-01-01'));

        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), 'wrong-station'));
    }

    // -------------------------------------------------------------------------
    // Rain statistics

    #[Test]
    public function it_computes_daily_and_weekly_rainfall_distributions(): void
    {
        $this->fakeHydrology();

        $statistic = app(GaugeStatisticsService::class)
            ->computeRain('52201', 1, CarbonImmutable::parse('2026-01-01'));

        $this->assertNotNull($statistic);
        $this->assertSame('rain', $statistic->gauge_type);
        $this->assertSame(365, $statistic->sample_count);

        $daily = $statistic->statistics['daily'];
        // Every other day is dry.
        $this->assertEqualsWithDelta(0.5, $daily['dry_fraction'], 0.01);
        $this->assertEqualsWithDelta(30.0, $daily['max']['value'], 0.001);
        $this->assertSame('2025-03-10', $daily['max']['date']);
        $this->assertSame(0.0, (float) $daily['histogram']['edges'][0]);

        // Rolling weekly totals start once seven days are available.
        $weekly = $statistic->statistics['weekly'];
        $this->assertSame(365 - 6, $weekly['samples']);
        $this->assertGreaterThan($daily['percentiles'][50], $weekly['percentiles'][50]);
    }

    // -------------------------------------------------------------------------
    // The command

    #[Test]
    public function the_command_computes_missing_statistics_for_every_catchment_gauge(): void
    {
        $this->fakeHydrology();
        Catchment::factory()->create(['gauges' => [
            ['name' => 'Wookey', 'rloi_id' => '3059'],
            ['name' => 'Priddy', 'station_id' => '52201', 'type' => 'rain'],
        ]]);
        // The same gauge in a second catchment is only computed once.
        Catchment::factory()->create(['gauges' => [['name' => 'Wookey again', 'rloi_id' => '3059', 'type' => 'river']]]);

        $this->artisan('gauges:compute-statistics', ['--years' => 1])
            ->expectsOutputToContain('Computed 2, up to date 0, failed 0.')
            ->assertSuccessful();

        $this->assertDatabaseHas('gauge_statistics', ['gauge_type' => 'river', 'gauge_ref' => '3059']);
        $this->assertDatabaseHas('gauge_statistics', ['gauge_type' => 'rain', 'gauge_ref' => '52201']);
        $this->assertSame(2, GaugeStatistic::count());
    }

    #[Test]
    public function the_command_only_recomputes_statistics_over_a_year_old(): void
    {
        $this->fakeHydrology();
        Catchment::factory()->create(['gauges' => [
            ['name' => 'Wookey', 'rloi_id' => '3059'],
            ['name' => 'Priddy', 'station_id' => '52201', 'type' => 'rain'],
        ]]);

        $this->stat('river', '3059', computedAt: now()->subDays(30));
        $this->stat('rain', '52201', computedAt: now()->subDays(400));

        $this->artisan('gauges:compute-statistics', ['--years' => 1])
            ->expectsOutputToContain('Computed 1, up to date 1, failed 0.')
            ->assertSuccessful();

        $this->assertTrue(GaugeStatistic::where('gauge_ref', '52201')->first()->computed_at->isToday());
        $this->assertFalse(GaugeStatistic::where('gauge_ref', '3059')->first()->computed_at->isToday());

        $this->artisan('gauges:compute-statistics', ['--years' => 1, '--force' => true, '--gauge' => '3059'])
            ->expectsOutputToContain('Computed 1, up to date 0, failed 0.')
            ->assertSuccessful();
        $this->assertTrue(GaugeStatistic::where('gauge_ref', '3059')->first()->computed_at->isToday());
    }

    #[Test]
    public function the_command_reports_a_gauge_it_cannot_fetch_and_carries_on(): void
    {
        Http::fake([
            'environment.data.gov.uk/flood-monitoring/id/stations?RLOIid=3059' => Http::response(['items' => [['stationReference' => '52205']]]),
            'environment.data.gov.uk/hydrology/*' => Http::response('', 503),
        ]);
        Catchment::factory()->create(['gauges' => [['name' => 'Wookey', 'rloi_id' => '3059']]]);

        $this->artisan('gauges:compute-statistics')
            ->expectsOutputToContain('HTTP 503')
            ->assertFailed();

        $this->assertSame(0, GaugeStatistic::count());
    }

    #[Test]
    public function a_gauge_the_archive_does_not_hold_is_a_warning_not_an_error(): void
    {
        Exceptions::fake();
        Http::fake([
            'environment.data.gov.uk/flood-monitoring/id/stations?RLOIid=9595' => Http::response(['items' => [['stationReference' => '5114']]]),
            'environment.data.gov.uk/hydrology/*' => Http::response(['items' => []]),
        ]);
        Catchment::factory()->create(['gauges' => [['name' => 'Peakshole Water', 'rloi_id' => '9595']]]);

        $this->artisan('gauges:compute-statistics')
            ->expectsOutputToContain('Station 5114 has no 15-minute level history');

        Exceptions::assertNothingReported();
    }

    #[Test]
    public function the_command_rejects_a_silly_number_of_years(): void
    {
        $this->artisan('gauges:compute-statistics', ['--years' => 0])->assertFailed();
    }

    #[Test]
    public function the_command_is_scheduled_weekly(): void
    {
        $this->app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();

        $events = collect(app(Schedule::class)->events())
            ->filter(fn ($e) => str_contains((string) $e->command, 'gauges:compute-statistics'));

        $this->assertCount(1, $events);
        $this->assertSame('17 3 * * 0', $events->first()->expression);
    }

    // -------------------------------------------------------------------------
    // Live readings

    #[Test]
    public function the_river_trend_looks_back_an_hour_and_ignores_jitter(): void
    {
        // Newest first, 15 minutes apart, ending at 10:00.
        $readings = fn (array $values) => array_map(
            fn ($v, $i) => ['dateTime' => gmdate('Y-m-d\TH:i:s\Z', strtotime('2026-06-14T10:00:00Z') - $i * 900), 'value' => $v],
            $values,
            array_keys($values)
        );

        // Newest first. A rise of 3 cm over the hour, despite a dip in between.
        $rising = RiverLevelService::trend($readings([0.53, 0.49, 0.51, 0.50, 0.50, 0.40]));
        $this->assertSame('Rising', $rising['trend']);
        $this->assertEqualsWithDelta(0.03, $rising['change'], 0.0001);
        $this->assertSame(60, $rising['minutes']);

        // 2 mm over the hour is steady.
        $this->assertSame('Steady', RiverLevelService::trend($readings([0.502, 0.51, 0.49, 0.50, 0.50]))['trend']);

        $this->assertSame('Falling', RiverLevelService::trend($readings([0.40, 0.45, 0.50, 0.55, 0.60]))['trend']);

        // With less than an hour of readings it compares with the oldest.
        $short = RiverLevelService::trend($readings([0.55, 0.50]));
        $this->assertSame('Rising', $short['trend']);
        $this->assertSame(15, $short['minutes']);

        $this->assertSame('Steady', RiverLevelService::trend($readings([0.5]))['trend']);
    }

    #[Test]
    public function rainfall_is_totalled_back_from_the_latest_reading(): void
    {
        $anchor = strtotime('2026-06-14T10:00:00Z');
        $readings = [];
        // A week and a bit of 15-minute readings: 0.2 mm each quarter-hour for
        // the last 30 minutes, nothing for the rest of the day, then 1 mm
        // every hour (on the hour) before that.
        for ($i = 0; $i < 700; ++$i) {
            $t = $anchor - $i * 900;
            $value = $i < 2 ? 0.2 : ($i >= 96 && $i % 4 === 0 ? 1.0 : 0.0);
            $readings[] = ['dateTime' => gmdate('Y-m-d\TH:i:s\Z', $t), 'value' => $value];
        }

        $totals = RainfallService::summarise($readings);

        $this->assertSame('2026-06-14T10:00:00Z', $totals['latest_time']);
        $this->assertSame(0.4, $totals['last_hour_mm']);
        $this->assertSame(0.0, $totals['previous_hour_mm']);
        $this->assertSame(0.4, $totals['last_24h_mm']);
        // Six days of hourly 1 mm after the first day.
        $this->assertSame(round(0.4 + 6 * 24, 1), $totals['last_7d_mm']);
        $this->assertSame(0.0, $totals['hours_since_rain']);

        $this->assertCount(96, RainfallService::lastDay($readings));

        // Without a full week of readings there's no weekly total.
        $this->assertNull(RainfallService::summarise(array_slice($readings, 0, 200))['last_7d_mm']);
    }

    #[Test]
    public function the_forecast_puts_live_gauges_in_context(): void
    {
        $this->actingAs(User::factory()->create());
        config(['services.pirate_weather.api_key' => 'test-key']);

        $catchment = Catchment::factory()->create(['gauges' => [
            ['name' => 'Wookey', 'rloi_id' => '3059', 'type' => 'river'],
            ['name' => 'Priddy', 'station_id' => '52201', 'type' => 'rain'],
        ]]);
        $cave = Cave::factory()->create([
            'cave_system_id' => CaveSystem::factory()->create(['catchment_id' => $catchment->id])->id,
            'location_lat' => 51.2,
            'location_lng' => -2.6,
        ]);

        // Statistics: level percentiles run 0.00..1.00 m, rain 0..100 mm.
        $this->stat('river', '3059', percentiles: array_map(fn ($i) => $i / 100, range(0, 100)));
        $this->stat('rain', '52201', series: ['daily', 'weekly'], percentiles: range(0, 100));

        Http::fake([
            'api.pirateweather.net/*' => Http::response(['currently' => ['temperature' => 10]]),
            'environment.data.gov.uk/flood-monitoring/id/stations?RLOIid=3059' => Http::response(['items' => [['stationReference' => '52205']]]),
            'environment.data.gov.uk/flood-monitoring/id/stations/52205/readings*' => Http::response(['items' => [
                ['dateTime' => '2026-12-01T10:00:00Z', 'value' => 0.75],
                ['dateTime' => '2026-12-01T09:00:00Z', 'value' => 0.80],
            ]]),
            'environment.data.gov.uk/flood-monitoring/id/stations/52205/stageScale' => Http::response(['items' => [
                'typicalRangeLow' => 0.419,
                'typicalRangeHigh' => 0.765,
                'maxOnRecord' => ['dateTime' => '2020-10-04T20:45:00', 'value' => 1.401],
                'minOnRecord' => ['dateTime' => '2005-09-02T11:45:00', 'value' => 0.1],
                'highestRecent' => ['dateTime' => '2013-12-24T05:30:00', 'value' => 1.099],
            ]]),
            'environment.data.gov.uk/flood-monitoring/id/stations/52201/readings*' => Http::response(['items' => [
                ['dateTime' => '2026-12-01T10:00:00Z', 'value' => 12.0],
                ['dateTime' => '2026-11-30T09:00:00Z', 'value' => 5.0], // over a day before: week only
            ]]),
            'environment.data.gov.uk/flood-monitoring/id/stations/52201' => Http::response(['items' => ['label' => 'Priddy']]),
        ]);

        $response = $this->getJson("/api/caves/{$cave->slug}/weather/forecast")->assertOk();

        $river = $response->json('data.river_levels.0');
        $this->assertSame('Falling', $river['trend']);
        $this->assertEqualsWithDelta(-0.05, $river['trend_change'], 0.0001);
        $this->assertSame(60, $river['trend_minutes']);
        $this->assertSame(1.401, $river['metadata']['maxOnRecord']);
        $this->assertSame('2020-10-04T20:45:00', $river['metadata']['maxOnRecordDate']);
        $this->assertSame('2005-09-02T11:45:00', $river['metadata']['minOnRecordDate']);
        $this->assertSame(1.099, $river['metadata']['highestRecent']);
        $this->assertEqualsWithDelta(75.0, $river['statistics']['level']['percentile'], 0.01);
        $this->assertSame(12, $river['statistics']['level']['month']);
        $this->assertSame('m', $river['statistics']['unit']);
        $this->assertCount(4, $river['statistics']['level']['histogram']['counts']);

        $rain = $response->json('data.rain_gauges.0');
        // The chart gets the last day only; the totals cover the week.
        $this->assertCount(1, $rain['readings']);
        $this->assertSame(12, (int) $rain['totals']['last_24h_mm']);
        $this->assertNull($rain['totals']['last_7d_mm']); // two readings aren't a week
        $this->assertEqualsWithDelta(12.0, $rain['statistics']['daily']['percentile'], 0.01);
        $this->assertNull($rain['statistics']['weekly']['percentile']);
    }

    #[Test]
    public function the_forecast_has_no_statistics_until_they_are_computed(): void
    {
        $this->actingAs(User::factory()->create());
        config(['services.pirate_weather.api_key' => 'test-key']);

        $catchment = Catchment::factory()->create(['gauges' => [['name' => 'Wookey', 'rloi_id' => '3059']]]);
        $cave = Cave::factory()->create([
            'cave_system_id' => CaveSystem::factory()->create(['catchment_id' => $catchment->id])->id,
            'location_lat' => 51.2,
            'location_lng' => -2.6,
        ]);

        Http::fake([
            'api.pirateweather.net/*' => Http::response(['currently' => ['temperature' => 10]]),
            'environment.data.gov.uk/flood-monitoring/id/stations?RLOIid=3059' => Http::response(['items' => [['stationReference' => '52205']]]),
            'environment.data.gov.uk/flood-monitoring/id/stations/52205/readings*' => Http::response(['items' => [
                ['dateTime' => '2026-12-01T10:00:00Z', 'value' => 0.75],
            ]]),
            'environment.data.gov.uk/flood-monitoring/id/stations/52205/stageScale' => Http::response(['items' => []]),
        ]);

        $this->getJson("/api/caves/{$cave->slug}/weather/forecast")
            ->assertOk()
            ->assertJsonPath('data.river_levels.0.statistics', null);
    }

    // -------------------------------------------------------------------------

    private function stat(string $type, string $ref, ?\DateTimeInterface $computedAt = null, array $series = ['level'], ?array $percentiles = null): GaugeStatistic
    {
        $percentiles ??= range(0, 100);
        $summary = [
            'samples' => 1000,
            'mean' => 50,
            'percentiles' => $percentiles,
            'histogram' => ['edges' => [0, 25, 50, 75, 100], 'counts' => [250, 250, 250, 250]],
            'months' => array_fill_keys(range(1, 12), ['samples' => 80, 'percentiles' => $percentiles, 'counts' => [20, 20, 20, 20]]),
            'max' => ['value' => 100, 'date' => '2024-01-01'],
        ];

        return GaugeStatistic::create([
            'gauge_type' => $type,
            'gauge_ref' => $ref,
            'period_start' => '2021-12-01',
            'period_end' => '2026-11-30',
            'sample_count' => 1000,
            'statistics' => ['unit' => $type === 'river' ? 'm' : 'mm'] + array_fill_keys($series, $summary),
            'computed_at' => $computedAt ?? now(),
        ]);
    }

    /**
     * Fake the flood-monitoring station lookup and the Hydrology API, serving
     * readings only for the requested date range like the real one does.
     *
     * River: four readings a day, about 1.0 m in January and 0.4 m otherwise,
     * with a 2.5 m flood on 4 July and a suspect 99 m reading that must be
     * dropped. Rain: 10–30 mm on even days of the year, dry on odd ones.
     */
    private function fakeHydrology(bool $extraStation = false): void
    {
        Http::fake(function (Request $request) use ($extraStation) {
            $url = $request->url();
            parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

            if (str_contains($url, 'flood-monitoring/id/stations?RLOIid=3059')) {
                return Http::response(['items' => [['stationReference' => '52205']]]);
            }

            if (str_contains($url, 'hydrology/id/stations')) {
                $ref = $query['stationReference'] ?? null;
                $items = [];
                if ($extraStation) {
                    $items[] = ['stationReference' => '43209', 'measures' => [['@id' => 'http://x/hydrology/id/measures/wrong-station-level-i-900-m-qualified']]];
                }
                if ($ref === '52205') {
                    $items[] = ['stationReference' => '52205', 'measures' => [
                        ['@id' => 'http://x/hydrology/id/measures/abc-level-max-86400-m-qualified'],
                        ['@id' => 'http://x/hydrology/id/measures/'.self::RIVER_MEASURE],
                    ]];
                }
                if ($ref === '52201') {
                    $items[] = ['stationReference' => '52201', 'measures' => [['@id' => 'http://x/hydrology/id/measures/'.self::RAIN_MEASURE]]];
                }

                return Http::response(['items' => $items]);
            }

            if (str_contains($url, 'readings.csv')) {
                $start = strtotime($query['mineq-date'].'T00:00:00Z');
                $end = strtotime($query['max-date'].'T00:00:00Z');
                $river = str_contains($url, self::RIVER_MEASURE);
                $rows = ['"measure","dateTime","date","value","completeness","quality","qcode"'];

                for ($t = $start, $i = 0; $t < $end; $t += $river ? 21600 : 86400, $i++) {
                    $dateTime = gmdate('Y-m-d\TH:i:s', $t);
                    $date = gmdate('Y-m-d', $t);
                    if ($river) {
                        $value = gmdate('n', $t) === '1' ? 1.0 + ($i % 10) * 0.01 : 0.4 + ($i % 10) * 0.01;
                        if ($dateTime === '2025-07-04T06:00:00') {
                            $value = 2.5;
                        }
                    } else {
                        $day = (int) gmdate('z', $t);
                        $value = $day % 2 === 0 ? 10 + ($day % 5) * 2.5 : 0.0;
                        if ($date === '2025-03-10') {
                            $value = 30.0;
                        }
                    }
                    $rows[] = sprintf('"m","%s","%s","%s","","Good",""', $dateTime, $date, $value);
                }

                if ($river) {
                    $rows[] = '"m","2025-05-01T00:01:00","2025-05-01","99","","Suspect",""';
                    $rows[] = '"m","2025-05-01T00:02:00","2025-05-01","","","Missing",""';
                } else {
                    // Rain marked Suspect pending QC is still used; Missing isn't.
                    $rows = array_map(fn ($r) => str_contains($r, '"2025-03-10"') ? str_replace('"Good"', '"Suspect"', $r) : $r, $rows);
                    $rows[] = '"m","2025-03-11T00:00:00","2025-03-11","99","","Missing",""';
                }

                return Http::response(implode("\n", $rows)."\n");
            }

            return Http::response('Not faked: '.$url, 404);
        });
    }
}
