<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Catchment;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class WarmGaugeCacheTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function it_refreshes_cached_readings_for_every_catchment_gauge_once(): void
    {
        Catchment::factory()->create(['gauges' => [
            ['name' => 'Wookey', 'rloi_id' => '3059'],
            ['name' => 'Priddy', 'station_id' => '52201', 'type' => 'rain'],
        ]]);
        Catchment::factory()->create(['gauges' => [['name' => 'Wookey again', 'rloi_id' => '3059']]]);

        Cache::put('river_level_readings_52205', [['dateTime' => '2026-12-01T00:00:00Z', 'value' => 0.5]], 1800);
        Cache::put('rainfall_readings_7d_52201', [['dateTime' => '2026-12-01T00:00:00Z', 'value' => 0.0, 'measure' => '']], 1800);

        Http::fake(function (Request $request) {
            $url = $request->url();

            return match (true) {
                str_contains($url, 'stations?RLOIid=3059') => Http::response(['items' => [['stationReference' => '52205']]]),
                str_contains($url, 'stations/52205/readings') => Http::response(['items' => [['dateTime' => '2026-12-02T12:00:00Z', 'value' => 0.9]]]),
                str_contains($url, 'stations/52205/stageScale') => Http::response(['items' => ['typicalRangeLow' => 0.4, 'typicalRangeHigh' => 0.8]]),
                str_contains($url, 'stations/52201/readings') => Http::response(['items' => [['dateTime' => '2026-12-02T12:00:00Z', 'value' => 1.2]]]),
                str_contains($url, 'stations/52201') => Http::response(['items' => ['label' => 'Priddy']]),
                default => Http::response([], 404),
            };
        });

        $this->artisan('gauges:warm')->expectsOutput('Warmed 2, failed 0.')->assertSuccessful();

        $this->assertSame(0.9, Cache::get('river_level_readings_52205')[0]['value']);
        $this->assertSame(1.2, Cache::get('rainfall_readings_7d_52201')[0]['value']);
        Http::assertSentCount(5);
    }
}
