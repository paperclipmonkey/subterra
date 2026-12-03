<?php

declare(strict_types=1);

namespace App\Services\EnvironmentAgency;

use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Sleep;
use Throwable;

/**
 * GETs from the Environment Agency's flood-monitoring API, and caches what it
 * gets back.
 *
 * The API is slow the first time a URL is asked for: 5 to 20 seconds while it
 * builds the answer, then well under 2 seconds once its own cache holds it.
 * A request we give up on still warms that cache, so a timeout isn't a
 * failure: the same URL a few seconds later usually comes straight back. So:
 *
 *  - INTERACTIVE (web requests) waits only briefly, and a timeout is logged
 *    at info, not error. The caller shows what it has cached, or tells the
 *    page to ask again shortly, when the EA will have the answer ready.
 *  - PATIENT (scheduled and queued work) waits longer and retries once the
 *    EA has had time to finish, so a cold URL is still fetched in one go.
 *
 * Neither mode logs a timeout as an error. A gauge that stays unreachable is
 * reported by `gauges:warm`, which knows how long it has been failing.
 */
class EaClient
{
    public const INTERACTIVE = 'interactive';
    public const PATIENT = 'patient';

    /** timeout and pause are seconds; attempts includes the first. */
    private const MODES = [
        self::INTERACTIVE => ['timeout' => 8, 'attempts' => 1, 'pause' => 0],
        self::PATIENT => ['timeout' => 30, 'attempts' => 3, 'pause' => 10],
    ];

    /** Cached answers are kept this long, so a long EA outage still shows the last readings. */
    private const KEEP = 30 * 86400;

    /** Marks a URL whose first fetch is still being built by the EA. */
    private const WARMING_FOR = 120;

    /** Worth asking again: the EA timing out, or busy. Anything else won't change. */
    private const RETRYABLE_STATUSES = [408, 425, 429, 500, 502, 503, 504];

    /**
     * GET several URLs at once.
     *
     * @param array<string, string> $urls name => url
     * @return array<string, Response|null> name => the successful response, or null
     */
    public function getMany(array $urls, string $mode): array
    {
        return array_map(
            fn (?Response $r) => $r?->successful() ? $r : null,
            $this->fetch($urls, $mode)
        );
    }

    public function get(string $url, string $mode): ?Response
    {
        return $this->getMany(['response' => $url], $mode)['response'];
    }

    /**
     * Like getMany(), but a definite failure (a 404, say) comes back as its
     * response, so it can be told apart from the EA not answering in time (null).
     *
     * @param array<string, string> $urls
     * @return array<string, Response|null>
     */
    private function fetch(array $urls, string $mode): array
    {
        ['timeout' => $timeout, 'attempts' => $attempts, 'pause' => $pause] = self::MODES[$mode];

        $results = array_fill_keys(array_keys($urls), null);
        $pending = $urls;

        for ($attempt = 1; $pending && $attempt <= $attempts; ++$attempt) {
            if ($attempt > 1) {
                Sleep::for($pause)->seconds();
            }

            foreach ($this->pool($pending, $timeout) as $name => $outcome) {
                if ($outcome instanceof Response && $outcome->successful()) {
                    $results[$name] = $outcome;
                    unset($pending[$name]);
                } elseif ($outcome instanceof Response && !in_array($outcome->status(), self::RETRYABLE_STATUSES, true)) {
                    // A 404 or similar: asking again won't help.
                    Log::info('Environment Agency request failed', ['url' => $urls[$name], 'status' => $outcome->status()]);
                    $results[$name] = $outcome;
                    unset($pending[$name]);
                }
            }
        }

        foreach ($pending as $url) {
            Log::log(
                $mode === self::INTERACTIVE ? 'info' : 'warning',
                'Environment Agency request timed out; it will be quick once the EA has built the answer',
                ['url' => $url, 'mode' => $mode, 'attempts' => $attempts, 'timeout' => $timeout]
            );
        }

        return $results;
    }

    /**
     * Cached values for several URLs, fetching those that are missing or older
     * than their `fresh` window (all of them on refresh). A failed fetch falls
     * back to whatever is cached, however old: a gauge's last readings, with
     * their timestamps, beat a blank card.
     *
     * Only non-empty parsed values are cached, so an empty or failed answer
     * never overwrites good data. An item with `cache_empty` also caches an
     * empty answer or a definite failure (a 404) as [], for things a station
     * may simply not have, so they aren't asked for on every page view.
     *
     * @param array<string, array{key: string, url: string, fresh: int, parse: callable(Response): mixed, cache_empty?: bool}> $items
     * @return array<string, mixed> name => parsed value, or null
     */
    public function remember(array $items, string $mode, bool $refresh = false): array
    {
        $values = [];
        $toFetch = [];

        foreach ($items as $name => $item) {
            $cached = self::envelope(Cache::get($item['key']));
            $values[$name] = $cached['value'] ?? null;

            $age = $cached ? now()->timestamp - $cached['at'] : null;
            if ($refresh || $age === null || $age >= $item['fresh']) {
                $toFetch[$name] = $item['url'];
            }
        }

        if (!$toFetch) {
            return $values;
        }

        foreach ($this->fetch($toFetch, $mode) as $name => $response) {
            $key = $items[$name]['key'];
            $cacheEmpty = $items[$name]['cache_empty'] ?? false;
            $parsed = match (true) {
                $response === null => null,
                $response->successful() => ($items[$name]['parse'])($response),
                default => $cacheEmpty ? [] : null,
            };

            if ($parsed !== null && ($parsed !== [] || $cacheEmpty)) {
                // An empty answer never replaces something we already had.
                $store = $parsed === [] && $values[$name] ? $values[$name] : $parsed;
                Cache::put($key, ['at' => now()->timestamp, 'value' => $store], self::KEEP);
                Cache::forget("{$key}:warming");
                $values[$name] = $store;
            } elseif ($response === null && $values[$name] === null) {
                // Nothing to show yet, but the EA is now building the answer.
                Cache::put("{$key}:warming", true, self::WARMING_FOR);
            }
        }

        return $values;
    }

    /** What's cached under a key, however old, without fetching. */
    public function cached(string $key): mixed
    {
        return self::envelope(Cache::get($key))['value'] ?? null;
    }

    /**
     * When the value under a cache key was fetched, or null if there's none.
     */
    public function fetchedAt(string $key): ?int
    {
        return self::envelope(Cache::get($key))['at'] ?? null;
    }

    /**
     * A cached value as {at, value}. Values cached before this class wrapped
     * them (a bare readings list, metadata array or station reference) count
     * as just fetched: they expire within half an hour of a deploy anyway.
     *
     * @return array{at: int, value: mixed}|null
     */
    private static function envelope(mixed $cached): ?array
    {
        if ($cached === null || $cached === [] || $cached === '') {
            return null;
        }

        if (is_array($cached) && count($cached) === 2 && array_key_exists('at', $cached) && array_key_exists('value', $cached)) {
            return $cached;
        }

        return ['at' => now()->timestamp, 'value' => $cached];
    }

    /**
     * Whether a cache key has nothing in it yet because its first fetch timed
     * out, so the page should ask again shortly rather than give up.
     */
    public function isWarming(string $key): bool
    {
        return (bool) Cache::get("{$key}:warming");
    }

    /**
     * @param array<string, string> $urls
     * @return array<string, Response|Throwable|null>
     */
    private function pool(array $urls, int $timeout): array
    {
        try {
            return Http::pool(fn (Pool $pool) => array_map(
                fn (string $name) => $pool->as($name)->connectTimeout(10)->timeout($timeout)->get($urls[$name]),
                array_keys($urls)
            ));
        } catch (Throwable $e) {
            // A pooled request reports its own failure; this is the pool itself.
            Log::info('Environment Agency request pool failed', ['message' => $e->getMessage()]);

            return array_fill_keys(array_keys($urls), $e);
        }
    }
}
