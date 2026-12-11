<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Jobs\RecordTripGaugeReadings;
use App\Models\Catchment;
use App\Models\CaveSystem;
use App\Models\GaugeStatistic;
use App\Models\Trip;
use App\Models\TripGaugeReading;
use App\Models\User;
use App\Services\TripGaugeReadingsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class TripGaugeReadingsTest extends TestCase
{
    use RefreshDatabase;

    private const RIVER_LEVEL = 'http://x/flood-monitoring/id/measures/52205-level-stage-i-15_min-mASD';
    private const RIVER_FLOW = 'http://x/flood-monitoring/id/measures/52205-flow--i-15_min-m3_s';
    private const RAIN = 'http://x/flood-monitoring/id/measures/52201-rainfall-tipping_bucket_raingauge-t-15_min-mm';

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-03-16 12:00:00');
    }

    #[Test]
    public function a_recent_trip_records_levels_and_rainfall_from_the_flood_monitoring_api(): void
    {
        $this->fakeFloodMonitoring();

        $trip = Trip::factory()->create([
            'cave_system_id' => $this->gaugedSystem()->id,
            'start_time' => '2026-03-14 11:00:00',
            'end_time' => '2026-03-14 15:00:00',
        ]);

        $river = TripGaugeReading::where('trip_id', $trip->id)->where('gauge_type', 'river')->sole();
        $this->assertSame('Wookey', $river->gauge_name);
        $this->assertSame(['time' => '2026-03-14T11:00:00Z', 'value' => 0.53], $river->readings['entry']);
        $this->assertSame(['time' => '2026-03-14T15:00:00Z', 'value' => 0.57], $river->readings['peak']);
        $this->assertSame(0.53, $river->readings['low']['value']);
        $this->assertSame(0.57, $river->readings['exit']['value']);
        // Three hours either side of the trip, level readings only.
        $series = $river->readings['series'];
        $this->assertSame(['2026-03-14T08:00:00Z', 0.5], $series[0]);
        $this->assertSame('2026-03-14T18:00:00Z', $series[count($series) - 1][0]);
        $this->assertCount(41, $series);

        $rain = TripGaugeReading::where('trip_id', $trip->id)->where('gauge_type', 'rain')->sole();
        $this->assertSame(9.6, $rain->readings['before_24h']);
        $this->assertSame(67.2, $rain->readings['before_7d']);
        $this->assertSame(1.6, $rain->readings['during']);
    }

    #[Test]
    public function an_older_trip_records_levels_from_the_hydrology_archive(): void
    {
        Http::fake(function (Request $request) {
            $url = $request->url();
            parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

            if (str_contains($url, 'stations?RLOIid=3059')) {
                return Http::response(['items' => [['stationReference' => '52205']]]);
            }
            if (str_contains($url, 'hydrology/id/stations')) {
                return Http::response(['items' => [['stationReference' => '52205', 'measures' => [
                    ['@id' => 'http://x/hydrology/id/measures/abc-level-i-900-m-qualified'],
                ]]]]);
            }
            if (str_contains($url, 'abc-level-i-900-m-qualified/readings.csv')) {
                $rows = ['"measure","dateTime","date","value","completeness","quality","qcode"'];
                $end = strtotime($query['max-date'].'T00:00:00Z');
                for ($t = strtotime($query['mineq-date'].'T00:00:00Z'); $t < $end; $t += 900) {
                    $rows[] = sprintf('"m","%s","%s","%s","","Good",""', gmdate('Y-m-d\TH:i:s', $t), gmdate('Y-m-d', $t), gmdate('H', $t) === '10' ? 0.42 : 0.4);
                }

                return Http::response(implode("\n", $rows));
            }

            return Http::response([], 404);
        });

        $trip = Trip::factory()->create([
            'cave_system_id' => $this->gaugedSystem(rain: false)->id,
            'start_time' => '2025-06-01 10:00:00',
            'end_time' => '2025-06-01 12:00:00',
        ]);

        $river = TripGaugeReading::where('trip_id', $trip->id)->sole();
        $this->assertSame(['time' => '2025-06-01T10:00:00Z', 'value' => 0.42], $river->readings['entry']);
        $this->assertSame(0.4, $river->readings['exit']['value']);
        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), 'flood-monitoring/id/stations/52205/readings'));
    }

    #[Test]
    public function a_trip_without_a_start_time_records_nothing_and_drops_old_readings(): void
    {
        $this->fakeFloodMonitoring();

        $trip = Trip::factory()->create([
            'cave_system_id' => $this->gaugedSystem()->id,
            'start_time' => '2026-03-14 11:00:00',
            'end_time' => '2026-03-14 15:00:00',
        ]);
        $this->assertSame(2, TripGaugeReading::where('trip_id', $trip->id)->count());
        $requests = count(Http::recorded());

        // Clearing the times re-queues the job, which used to throw a TypeError.
        $trip->update(['start_time' => null, 'end_time' => null]);

        $this->assertSame(0, TripGaugeReading::where('trip_id', $trip->id)->count());
        $this->assertCount($requests, Http::recorded());
        $this->assertTrue(app(TripGaugeReadingsService::class)->record($trip->fresh()));
    }

    #[Test]
    public function readings_are_queued_when_a_trip_is_logged_in_or_moved_into_a_gauged_system(): void
    {
        Bus::fake([RecordTripGaugeReadings::class]);

        $trip = Trip::factory()->create();
        Bus::assertNotDispatched(RecordTripGaugeReadings::class);

        $trip->update(['cave_system_id' => $this->gaugedSystem()->id]);
        Bus::assertDispatchedTimes(RecordTripGaugeReadings::class, 1);

        Trip::factory()->create(['cave_system_id' => $trip->cave_system_id]);
        Bus::assertDispatchedTimes(RecordTripGaugeReadings::class, 2);
    }

    #[Test]
    public function the_backfill_records_only_trips_without_readings(): void
    {
        Bus::fake([RecordTripGaugeReadings::class]);
        $system = $this->gaugedSystem();
        $missing = Trip::factory()->create(['cave_system_id' => $system->id, 'start_time' => '2026-03-14 11:00:00', 'end_time' => '2026-03-14 15:00:00']);
        $recorded = Trip::factory()->create(['cave_system_id' => $system->id, 'start_time' => '2026-03-14 11:00:00', 'end_time' => '2026-03-14 15:00:00']);
        $existing = TripGaugeReading::create(['trip_id' => $recorded->id, 'gauge_type' => 'river', 'gauge_ref' => '3059', 'gauge_name' => 'Wookey', 'readings' => ['entry' => null]]);

        $this->fakeFloodMonitoring();
        $this->artisan('trips:record-gauge-readings')->expectsOutput('Recorded 1 trips, 0 incomplete.')->assertSuccessful();

        $this->assertSame(2, TripGaugeReading::where('trip_id', $missing->id)->count());
        $this->assertSame(['entry' => null], $existing->fresh()->readings);
    }

    #[Test]
    public function conditions_compare_the_trip_with_the_gauge_history_and_now(): void
    {
        $trip = Trip::factory()->create(['visibility' => 'public', 'start_time' => '2026-03-14 11:00:00', 'end_time' => '2026-03-14 15:00:00']);
        TripGaugeReading::create(['trip_id' => $trip->id, 'gauge_type' => 'river', 'gauge_ref' => '3059', 'gauge_name' => 'Wookey', 'readings' => [
            'entry' => ['time' => '2026-03-14T11:00:00Z', 'value' => 0.565],
        ]]);
        $this->riverStatistic();
        Cache::put('river_level_station_ref_3059', '52205', 60);
        Cache::put('river_level_readings_52205', [['dateTime' => '2026-03-16T11:45:00Z', 'value' => 1.16]], 60);
        Cache::put('river_level_metadata_52205', [], 60);
        Http::preventStrayRequests();

        $this->getJson("/api/trips/{$trip->short_id}/conditions")
            ->assertOk()
            ->assertJsonPath('data.gauges.0.name', 'Wookey')
            ->assertJsonPath('data.gauges.0.readings.entry.value', 0.565)
            ->assertJsonPath('data.gauges.0.statistics.level.percentile', 53)
            ->assertJsonPath('data.gauges.0.statistics.level.month', 3)
            ->assertJsonPath('data.gauges.0.now.value', 1.16);
    }

    #[Test]
    public function conditions_are_hidden_with_the_trip(): void
    {
        $trip = Trip::factory()->create(['visibility' => 'private']);

        $this->actingAs(User::factory()->create())
            ->getJson("/api/trips/{$trip->short_id}/conditions")
            ->assertNotFound();
    }

    private function gaugedSystem(bool $rain = true): CaveSystem
    {
        $gauges = [['name' => 'Wookey', 'rloi_id' => '3059']];
        if ($rain) {
            $gauges[] = ['name' => 'Priddy', 'station_id' => '52201', 'type' => 'rain'];
        }

        return CaveSystem::factory()->create(['catchment_id' => Catchment::factory()->create(['gauges' => $gauges])->id]);
    }

    /**
     * Wookey rises a centimetre an hour from 0.50 m at 08:00 to 0.57 m at 15:00
     * on 14 March, then falls; Priddy records 0.1 mm every 15 minutes all week.
     */
    private function fakeFloodMonitoring(): void
    {
        Http::fake(function (Request $request) {
            $url = $request->url();
            parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

            if (str_contains($url, 'stations?RLOIid=3059')) {
                return Http::response(['items' => [['stationReference' => '52205']]]);
            }

            $from = strtotime($query['startdate'] ?? '2000-01-01');
            $until = strtotime(($query['enddate'] ?? '2000-01-01').' 23:45:00');
            $items = [];

            if (str_contains($url, 'stations/52205/readings')) {
                $peak = strtotime('2026-03-14 15:00:00');
                for ($t = $from; $t <= $until; $t += 900) {
                    $hours = ($t - strtotime('2026-03-14 08:00:00')) / 3600;
                    $value = $t <= $peak ? 0.5 + $hours * 0.01 : 0.57 - ($t - $peak) / 3600 * 0.01;
                    $items[] = ['dateTime' => gmdate('Y-m-d\TH:i:s\Z', $t), 'measure' => self::RIVER_LEVEL, 'value' => round($value, 4)];
                    $items[] = ['dateTime' => gmdate('Y-m-d\TH:i:s\Z', $t), 'measure' => self::RIVER_FLOW, 'value' => 9.9];
                }

                return Http::response(['items' => $items]);
            }

            if (str_contains($url, 'stations/52201/readings')) {
                for ($t = $from; $t <= $until; $t += 900) {
                    $items[] = ['dateTime' => gmdate('Y-m-d\TH:i:s\Z', $t), 'measure' => self::RAIN, 'value' => 0.1];
                }

                return Http::response(['items' => $items]);
            }

            return Http::response([], 404);
        });
    }

    private function riverStatistic(): void
    {
        // p0..p100 run evenly from 0.30 m to 0.80 m.
        $percentiles = array_map(fn ($i) => round(0.3 + $i * 0.005, 3), range(0, 100));
        $summary = [
            'samples' => 1000,
            'mean' => 0.55,
            'percentiles' => $percentiles,
            'histogram' => ['edges' => [0.3, 0.55, 0.8], 'counts' => [500, 500]],
            'months' => [3 => ['samples' => 100, 'percentiles' => $percentiles, 'counts' => [50, 50]]],
        ];

        GaugeStatistic::create([
            'gauge_type' => 'river',
            'gauge_ref' => '3059',
            'period_start' => '2021-03-16',
            'period_end' => '2026-03-15',
            'sample_count' => 1000,
            'statistics' => ['unit' => 'm', 'level' => $summary],
            'computed_at' => now(),
        ]);
    }
}
