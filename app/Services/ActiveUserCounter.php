<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Counts distinct active users per day, week and month (and per club each
 * month) without keeping any record of who was active. Each period gets a
 * random salt that expires with it, so once a period ends its tokens can't be
 * tied back to anyone; only the aggregate totals in usage_counters remain.
 */
class ActiveUserCounter
{
    public const PERIODS = ['day', 'week', 'month'];

    public function record(User $user): void
    {
        if (!$this->firstSightingIn('day', $user)) {
            return;
        }

        if ($user->hasRole('platform_admin')) {
            return;
        }

        $this->increment('day');

        if ($this->firstSightingIn('week', $user)) {
            $this->increment('week');
        }

        if ($this->firstSightingIn('month', $user)) {
            $this->increment('month');

            $user->clubs()->wherePivot('status', 'approved')->pluck('clubs.id')
                ->each(fn ($clubId) => $this->increment('month', (int) $clubId));
        }
    }

    public static function periodStart(string $period, ?CarbonImmutable $at = null): CarbonImmutable
    {
        $at ??= CarbonImmutable::now();

        return match ($period) {
            'day' => $at->startOfDay(),
            'week' => $at->startOfWeek(),
            'month' => $at->startOfMonth(),
            default => throw new \InvalidArgumentException("Unknown period [{$period}]"),
        };
    }

    public static function metric(string $period): string
    {
        return "active_users_{$period}";
    }

    private function firstSightingIn(string $period, User $user): bool
    {
        $start = self::periodStart($period);
        $expires = $start->endOf($period);
        $scope = "usage:{$period}:{$start->toDateString()}";

        Cache::add("{$scope}:salt", Str::random(40), $expires);
        $token = hash_hmac('sha256', (string) $user->id, (string) Cache::get("{$scope}:salt"));

        return Cache::add("{$scope}:{$token}", true, $expires);
    }

    private function increment(string $period, int $clubId = 0): void
    {
        DB::table('usage_counters')->upsert(
            [['metric' => self::metric($period), 'date' => self::periodStart($period)->toDateString(), 'club_id' => $clubId, 'total' => 1]],
            ['metric', 'date', 'club_id'],
            ['total' => DB::raw('usage_counters.total + 1')],
        );
    }
}
