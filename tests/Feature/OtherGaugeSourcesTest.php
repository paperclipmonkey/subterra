<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Catchment;
use App\Models\Cave;
use App\Models\CaveSystem;
use App\Models\Trip;
use App\Models\TripGaugeReading;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Gauges the Environment Agency doesn't cover: Natural Resources Wales river
 * levels, and in-cave sensors published on ThingSpeak (OFD's streamway depth).
 */
class OtherGaugeSourcesTest extends TestCase
{
    use RefreshDatabase;

    private const OFD_DEPTH = ['name' => 'OFD1 Streamway', 'type' => 'river', 'source' => 'thingspeak', 'channel_id' => '2574933', 'field' => 1, 'scale' => 0.001];
    private const OFD_RAIN = ['name' => 'SWCC Rain', 'type' => 'rain', 'source' => 'thingspeak', 'channel_id' => '2574933', 'field' => 2];
    private const TAWE = ['name' => 'Tawe at Craig y Nos', 'type' => 'river', 'source' => 'nrw', 'station_id' => '4091', 'parameter_id' => '152'];

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-20 12:00:00');
    }

    #[Test]
    public function the_forecast_shows_thingspeak_and_nrw_gauges_without_asking_the_ea(): void
    {
        config(['services.pirate_weather.api_key' => 'test-key']);
        $this->fakeSources();
        $cave = $this->caveWith([self::OFD_DEPTH, self::OFD_RAIN, self::TAWE]);

        $response = $this->actingAs(User::factory()->create())
            ->getJson("/api/caves/{$cave->slug}/weather/forecast")
            ->assertOk();

        $ofd = $response->json('data.river_levels.0');
        $this->assertSame('OFD1 Streamway', $ofd['name']);
        $this->assertSame('thingspeak', $ofd['source']);
        $this->assertSame('https://thingspeak.com/channels/2574933', $ofd['source_url']);
        // mm to metres, the out-of-order row put back in its place, nulls skipped
        $this->assertSame(0.9, $ofd['latest_value']);
        $this->assertSame('2026-12-20T11:50:00Z', $ofd['latest_time']);
        $this->assertSame(['2026-12-20T11:50:00Z', '2026-12-20T11:40:00Z', '2026-12-20T10:40:00Z'], array_column($ofd['reading'], 'dateTime'));
        $this->assertSame('Rising', $ofd['trend']);
        $this->assertNull($ofd['statistics']);

        $tawe = $response->json('data.river_levels.1');
        $this->assertSame('nrw', $tawe['source']);
        $this->assertSame('https://rivers-and-seas.naturalresources.wales/Station/4091', $tawe['source_url']);
        $this->assertSame(0.662, $tawe['latest_value']);

        $rain = $response->json('data.rain_gauges.0');
        $this->assertSame('SWCC Rain', $rain['name']);
        $this->assertEquals(1.5, $rain['totals']['last_24h_mm']);

        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), 'environment.data.gov.uk'));
        // Far enough back that a half-hourly gauge still covers the whole week.
        Http::assertSent(fn (Request $r) => str_contains($r->url(), 'fields/2.json') && $r->data()['start'] <= '2026-12-13 11:30:00');
    }

    #[Test]
    public function a_trip_records_the_sensor_and_its_conditions_read_it_now(): void
    {
        $this->fakeSources();
        $system = $this->caveWith([self::OFD_DEPTH])->system;

        $trip = Trip::factory()->create([
            'cave_system_id' => $system->id,
            'visibility' => 'public',
            'start_time' => '2026-12-20 10:40:00',
            'end_time' => '2026-12-20 11:40:00',
        ]);

        $reading = TripGaugeReading::where('trip_id', $trip->id)->sole();
        $this->assertSame('thingspeak:2574933:1', $reading->gauge_ref);
        $this->assertSame(['time' => '2026-12-20T10:40:00Z', 'value' => 0.85], $reading->readings['entry']);
        $this->assertSame(0.87, $reading->readings['peak']['value']);

        $this->getJson("/api/trips/{$trip->short_id}/conditions")
            ->assertOk()
            ->assertJsonPath('data.gauges.0.now.value', 0.9);

        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), 'environment.data.gov.uk'));
    }

    #[Test]
    public function gauges_warm_refreshes_them_and_statistics_leave_them_alone(): void
    {
        $this->fakeSources();
        Catchment::factory()->create(['gauges' => [self::OFD_DEPTH, self::TAWE]]);

        $this->artisan('gauges:warm')->expectsOutput('Warmed 2, failed 0.')->assertSuccessful();
        $this->artisan('gauges:compute-statistics')->expectsOutputToContain('Computed 0, up to date 0, failed 0.');
    }

    #[Test]
    public function an_admin_can_save_them_and_must_say_which_channel_field(): void
    {
        $admin = User::factory()->dataAdmin()->create();

        $this->actingAs($admin)->postJson('/api/admin/catchments', [
            'name' => 'Ogof Ffynnon Ddu',
            'reference_id' => 'OFD',
            'gauges' => [self::OFD_DEPTH, self::TAWE],
        ])->assertCreated();

        $this->assertEquals([self::OFD_DEPTH, self::TAWE], Catchment::where('reference_id', 'OFD')->sole()->gauges);

        $this->actingAs($admin)->postJson('/api/admin/catchments', [
            'name' => 'No field',
            'reference_id' => 'NOFIELD',
            'gauges' => [['name' => 'Sensor', 'type' => 'river', 'source' => 'thingspeak', 'channel_id' => '1']],
        ])->assertJsonValidationErrors('gauges.0.field');
    }

    private function caveWith(array $gauges): Cave
    {
        $system = CaveSystem::factory()->create(['catchment_id' => Catchment::factory()->create(['gauges' => $gauges])->id]);

        return Cave::factory()->create(['cave_system_id' => $system->id, 'location_lat' => 51.8235, 'location_lng' => -3.673]);
    }

    /**
     * OFD's depth logger rises from 850 to 900 mm over the morning, with a
     * late-arriving row and the rain logger's rows (null depth) in between.
     */
    private function fakeSources(): void
    {
        Http::fake([
            'api.pirateweather.net/*' => Http::response(['currently' => [], 'hourly' => [], 'daily' => []]),
            'api.thingspeak.com/channels/2574933/fields/1.json*' => Http::response(['feeds' => [
                ['created_at' => '2026-12-20T10:40:00Z', 'field1' => '850'],
                ['created_at' => '2026-12-20T11:50:00Z', 'field1' => '900'],
                ['created_at' => '2026-12-20T11:45:00Z', 'field1' => null],
                ['created_at' => '2026-12-20T11:40:00Z', 'field1' => '870'],
            ]]),
            'api.thingspeak.com/channels/2574933/fields/2.json*' => Http::response(['feeds' => [
                ['created_at' => '2026-12-20T10:30:00Z', 'field2' => '1.0'],
                ['created_at' => '2026-12-20T11:00:00Z', 'field2' => null],
                ['created_at' => '2026-12-20T11:30:00Z', 'field2' => '0.5'],
            ]]),
            'rivers-and-seas.naturalresources.wales/graph/getdata*' => Http::response(['data' => [
                ['x' => '2026-12-20T11:15:00Z', 'y' => 0.665],
                ['x' => '2026-12-20T11:30:00Z', 'y' => 0.662],
            ]]),
        ]);
    }
}
