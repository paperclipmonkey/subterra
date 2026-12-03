<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\EnvironmentAgency\EaClient;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Sleep;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class EaClientTest extends TestCase
{
    private const URL = 'https://environment.data.gov.uk/flood-monitoring/id/stations/1/readings';

    /** Requests made to the faked EA, timed-out ones included (Http doesn't record those). */
    private int $calls = 0;

    protected function setUp(): void
    {
        parent::setUp();
        Sleep::fake();
        Log::spy();
    }

    /** Times out $timeouts times, then answers. */
    private function slowThenReady(int $timeouts, array $body = ['items' => [1, 2]]): void
    {
        Http::fake([self::URL => function () use ($timeouts, $body) {
            if (++$this->calls <= $timeouts) {
                throw new ConnectionException('cURL error 28: Operation timed out');
            }

            return Http::response($body);
        }]);
    }

    private function item(array $overrides = []): array
    {
        return ['readings' => [
            'key' => 'readings_1',
            'url' => self::URL,
            'fresh' => 3600,
            'parse' => fn (Response $r) => $r->json()['items'] ?? [],
            ...$overrides,
        ]];
    }

    #[Test]
    public function patient_mode_retries_a_timeout_once_the_ea_has_had_time_to_build_the_answer(): void
    {
        $this->slowThenReady(1);

        $response = app(EaClient::class)->get(self::URL, EaClient::PATIENT);

        $this->assertSame([1, 2], $response?->json('items'));
        $this->assertSame(2, $this->calls);
        Sleep::assertSleptTimes(1);
        Log::shouldNotHaveReceived('error');
    }

    #[Test]
    public function interactive_mode_gives_up_after_one_try_and_logs_it_below_error(): void
    {
        $this->slowThenReady(1);

        $this->assertNull(app(EaClient::class)->get(self::URL, EaClient::INTERACTIVE));

        $this->assertSame(1, $this->calls);
        Sleep::assertNeverSlept();
        Log::shouldHaveReceived('log')->with('info', \Mockery::type('string'), \Mockery::type('array'))->once();
        Log::shouldNotHaveReceived('error');
    }

    #[Test]
    public function a_definite_failure_is_not_retried(): void
    {
        Http::fake([self::URL => Http::response([], 404)]);

        $this->assertNull(app(EaClient::class)->get(self::URL, EaClient::PATIENT));

        Http::assertSentCount(1);
        Log::shouldNotHaveReceived('error');
    }

    #[Test]
    public function a_first_fetch_that_times_out_marks_the_key_as_warming_until_it_arrives(): void
    {
        $this->slowThenReady(1);
        $ea = app(EaClient::class);

        $this->assertSame(['readings' => null], $ea->remember($this->item(), EaClient::INTERACTIVE));
        $this->assertTrue($ea->isWarming('readings_1'));

        $this->assertSame(['readings' => [1, 2]], $ea->remember($this->item(), EaClient::INTERACTIVE));
        $this->assertFalse($ea->isWarming('readings_1'));
        $this->assertSame([1, 2], $ea->cached('readings_1'));
    }

    #[Test]
    public function a_failed_refresh_falls_back_to_the_last_answer_without_marking_it_warming(): void
    {
        Cache::put('readings_1', ['at' => now()->subHours(5)->timestamp, 'value' => [9]], 3600);
        $this->slowThenReady(5);
        $ea = app(EaClient::class);

        $this->assertSame(['readings' => [9]], $ea->remember($this->item(), EaClient::INTERACTIVE));
        $this->assertFalse($ea->isWarming('readings_1'));
        $this->assertSame(now()->subHours(5)->timestamp, $ea->fetchedAt('readings_1'));
    }

    #[Test]
    public function a_fresh_cached_answer_is_used_without_asking_the_ea(): void
    {
        Http::fake();
        Cache::put('readings_1', ['at' => now()->subMinutes(5)->timestamp, 'value' => [9]], 3600);

        $this->assertSame(['readings' => [9]], app(EaClient::class)->remember($this->item(), EaClient::INTERACTIVE));
        Http::assertNothingSent();
    }

    #[Test]
    public function a_value_cached_before_the_envelope_still_counts(): void
    {
        Http::fake();
        Cache::put('readings_1', [9], 3600);

        $this->assertSame(['readings' => [9]], app(EaClient::class)->remember($this->item(), EaClient::INTERACTIVE));
        Http::assertNothingSent();
    }

    #[Test]
    public function an_empty_answer_never_replaces_good_data(): void
    {
        Cache::put('readings_1', ['at' => now()->subHours(5)->timestamp, 'value' => [9]], 3600);
        Http::fake([self::URL => Http::response(['items' => []])]);

        $values = app(EaClient::class)->remember($this->item(['cache_empty' => true]), EaClient::INTERACTIVE);

        $this->assertSame(['readings' => [9]], $values);
        $this->assertSame([9], app(EaClient::class)->cached('readings_1'));
    }

    #[Test]
    public function something_a_station_does_not_have_is_remembered_rather_than_asked_for_every_time(): void
    {
        Http::fake([self::URL => Http::response([], 404)]);
        $ea = app(EaClient::class);

        $ea->remember($this->item(['cache_empty' => true]), EaClient::INTERACTIVE);
        $ea->remember($this->item(['cache_empty' => true]), EaClient::INTERACTIVE);

        Http::assertSentCount(1);
        $this->assertFalse($ea->isWarming('readings_1'));
    }
}
