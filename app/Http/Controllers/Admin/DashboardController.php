<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\ApiInteraction;
use App\Models\Booking;
use App\Models\Callout;
use App\Models\Cave;
use App\Models\CaveSystem;
use App\Models\Club;
use App\Models\Collection;
use App\Models\SuggestedEdit;
use App\Models\Trip;
use App\Models\User;
use App\Services\ActiveUserCounter;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class DashboardController extends Controller
{
    /**
     * Get the most popular records across the system.
     */
    public function popularRecords(): JsonResponse
    {
        $thirtyDaysAgo = now()->subDays(30);

        $interactions = ApiInteraction::where('created_at', '>=', $thirtyDaysAgo)
            ->select(
                'trackable_type',
                'trackable_id',
                DB::raw('COUNT(*) as total_interactions')
            )
        ->groupBy('trackable_type', 'trackable_id')
        ->orderBy('total_interactions', 'desc')
        ->limit(10)
        ->get();

        // Group interactions by type for efficient querying
        $interactionsByType = $interactions->groupBy('trackable_type');

        // Fetch all models in bulk queries
        $modelCache = [];
        foreach ($interactionsByType as $type => $typeInteractions) {
            $ids = $typeInteractions->pluck('trackable_id')->toArray();
            if (class_exists($type)) {
                $modelCache[$type] = $type::whereIn('id', $ids)->get()->keyBy('id');
            }
        }

        // Fetch all sparkline data in a single query
        $typeIdPairs = $interactions->map(function ($interaction) {
            return [
                'type' => $interaction->trackable_type,
                'id' => $interaction->trackable_id,
            ];
        });

        // Build sparkline cache
        $sparklineCache = $this->getSparklineDataBulk($typeIdPairs, $thirtyDaysAgo);

        // Map interactions to results
        $popularRecords = $interactions->map(function ($interaction) use ($modelCache, $sparklineCache) {
            $model = $modelCache[$interaction->trackable_type][$interaction->trackable_id] ?? null;

            if (!$model) {
                // Log missing models to help identify data integrity issues
                \Log::warning('API interaction tracked for missing model', [
                    'trackable_type' => $interaction->trackable_type,
                    'trackable_id' => $interaction->trackable_id,
                    'total_interactions' => $interaction->total_interactions,
                ]);

                return;
            }

            $cacheKey = $interaction->trackable_type.':'.$interaction->trackable_id;
            $sparklineData = $sparklineCache[$cacheKey] ?? array_fill(0, 30, 0);

            return [
                'type' => class_basename($interaction->trackable_type),
                'id' => $interaction->trackable_id,
                'identifier' => $model->getRouteKey(),
                'name' => $this->getModelName($model),
                'total_interactions' => $interaction->total_interactions,
                'sparkline' => $sparklineData,
            ];
        })
        ->filter() // Remove null entries
        ->values();

        // Generate labels for the last 30 days
        $labels = [];
        for ($i = 29; $i >= 0; --$i) {
            $labels[] = now()->subDays($i)->format('Y-m-d');
        }

        return response()->json([
            'labels' => $labels,
            'data' => $popularRecords,
        ]);
    }

    /**
     * Get sparkline data for multiple records in bulk.
     */
    private function getSparklineDataBulk($typeIdPairs, $thirtyDaysAgo): array
    {
        // Fetch all interactions for all type/id pairs in a single query
        $allInteractions = ApiInteraction::where('created_at', '>=', $thirtyDaysAgo)
            ->where(function ($query) use ($typeIdPairs) {
                foreach ($typeIdPairs as $pair) {
                    $query->orWhere(function ($q) use ($pair) {
                        $q->where('trackable_type', $pair['type'])
                          ->where('trackable_id', $pair['id']);
                    });
                }
            })
            ->select(
                'trackable_type',
                'trackable_id',
                DB::raw('DATE(created_at) as date'),
                DB::raw('COUNT(*) as count')
            )
            ->groupBy('trackable_type', 'trackable_id', 'date')
            ->orderBy('date')
            ->get();

        // Organize data by type:id
        $dailyCountsByRecord = [];
        foreach ($allInteractions as $interaction) {
            $key = $interaction->trackable_type.':'.$interaction->trackable_id;
            $dailyCountsByRecord[$key][$interaction->date] = $interaction->count;
        }

        // Generate sparklines with missing days filled in
        $sparklineCache = [];
        foreach ($typeIdPairs as $pair) {
            $key = $pair['type'].':'.$pair['id'];
            $dailyCounts = $dailyCountsByRecord[$key] ?? [];

            $sparkline = [];
            for ($i = 29; $i >= 0; --$i) {
                $date = now()->subDays($i)->format('Y-m-d');
                $sparkline[] = $dailyCounts[$date] ?? 0;
            }

            $sparklineCache[$key] = $sparkline;
        }

        return $sparklineCache;
    }

    /**
     * Get a display name for the model.
     */
    private function getModelName($model): string
    {
        return $model->name ?? $model->title ?? $model->slug ?? 'Unknown';
    }

    /**
     * Platform usage for the admin metrics page. Every figure is an aggregate;
     * nothing here identifies an individual user.
     */
    public function usage(Request $request): JsonResponse
    {
        $days = (int) ($request->validate(['days' => 'sometimes|integer|in:30,90,365'])['days'] ?? 30);

        $today = CarbonImmutable::now()->startOfDay();
        $from = $today->subDays($days - 1);
        $labels = [];
        for ($day = $from; $day <= $today; $day = $day->addDay()) {
            $labels[] = $day->toDateString();
        }

        $dailyActive = $this->platformCounters()->where('metric', ActiveUserCounter::metric('day'));
        $activeUsers = (clone $dailyActive)->where('date', '>=', $from->toDateString())->pluck('total', 'date')->all();

        return response()->json([
            'tracking_since' => $dailyActive->min('date'),
            'active_users' => $this->activeUserSummary(),
            'labels' => $labels,
            'series' => [
                'active_users' => $this->alignTo($labels, $activeUsers),
                'signups' => $this->alignTo($labels, $this->countPerDay(User::query(), 'created_at', $from)),
                'trips' => $this->alignTo($labels, $this->countPerDay(Trip::query(), 'created_at', $from)),
            ],
            'monthly_active_users' => $this->monthlyActiveUsers(),
            'activity' => $this->activity($from, $today->addDay(), $days),
            'totals' => [
                'users' => User::count(),
                'trips' => Trip::count(),
                'caves' => Cave::count(),
                'cave_systems' => CaveSystem::count(),
                'clubs' => Club::count(),
            ],
        ]);
    }

    /**
     * Per-club popularity: membership, activity and page views. Active member
     * counts of 1 or 2 are withheld so a small club's figure can't single anyone out.
     */
    public function clubs(Request $request): JsonResponse
    {
        $days = (int) ($request->validate(['days' => 'sometimes|integer|in:30,90,365'])['days'] ?? 30);
        $from = CarbonImmutable::now()->startOfDay()->subDays($days - 1);
        $thisMonth = ActiveUserCounter::periodStart('month');

        $activeMembers = DB::table('usage_counters')
            ->where('metric', ActiveUserCounter::metric('month'))
            ->where('club_id', '>', 0)
            ->whereIn('date', [$thisMonth->toDateString(), $thisMonth->subMonth()->toDateString()])
            ->get(['club_id', 'date', 'total'])
            ->groupBy('club_id');

        $newMembers = DB::table('club_user')
            ->where('status', 'approved')
            ->where('approved_at', '>=', $from)
            ->groupBy('club_id')
            ->selectRaw('club_id, COUNT(*) as total')
            ->pluck('total', 'club_id');

        $tripsLogged = DB::table('club_user')
            ->join('trip_user', 'trip_user.user_id', '=', 'club_user.user_id')
            ->join('trips', 'trips.id', '=', 'trip_user.trip_id')
            ->where('club_user.status', 'approved')
            ->where('trips.created_at', '>=', $from)
            ->groupBy('club_user.club_id')
            ->selectRaw('club_user.club_id, COUNT(DISTINCT trips.id) as total')
            ->pluck('total', 'club_id');

        $views = ApiInteraction::where('trackable_type', Club::class)
            ->where('created_at', '>=', $from)
            ->groupBy('trackable_id')
            ->selectRaw('trackable_id, COUNT(*) as total')
            ->pluck('total', 'trackable_id');

        $withheld = fn (?int $total) => $total !== null && $total > 0 && $total < 3 ? null : (int) $total;

        $clubs = Club::where('is_active', true)
            ->where('slug', '!=', Club::SLUG_DIRECT_INDIVIDUAL)
            ->withCount('approvedUsers')
            ->get()
            ->map(function (Club $club) use ($activeMembers, $newMembers, $tripsLogged, $views, $thisMonth, $withheld) {
                $active = collect($activeMembers[$club->id] ?? [])->mapWithKeys(fn ($row) => [CarbonImmutable::parse($row->date)->toDateString() => (int) $row->total]);

                return [
                    'id' => $club->id,
                    'name' => $club->name,
                    'slug' => $club->slug,
                    'members' => $club->approved_users_count,
                    'new_members' => (int) ($newMembers[$club->id] ?? 0),
                    'trips_logged' => (int) ($tripsLogged[$club->id] ?? 0),
                    'views' => (int) ($views[(string) $club->id] ?? 0),
                    'active_members' => $withheld($active[$thisMonth->toDateString()] ?? 0),
                    'active_members_last_month' => $withheld($active[$thisMonth->subMonth()->toDateString()] ?? 0),
                ];
            });

        return response()->json([
            'data' => $clubs->sortByDesc(fn (array $club) => [$club['active_members'] ?? 1, $club['trips_logged'], $club['members']])->values(),
        ]);
    }

    private function platformCounters(): \Illuminate\Database\Query\Builder
    {
        return DB::table('usage_counters')->where('club_id', 0);
    }

    private function activeUserSummary(): array
    {
        $summary = [];
        foreach (ActiveUserCounter::PERIODS as $period) {
            $current = ActiveUserCounter::periodStart($period);
            $previous = match ($period) {
                'day' => $current->subDay(),
                'week' => $current->subWeek(),
                'month' => $current->subMonth(),
            };

            $totals = $this->platformCounters()
                ->where('metric', ActiveUserCounter::metric($period))
                ->whereIn('date', [$current->toDateString(), $previous->toDateString()])
                ->pluck('total', 'date');

            $summary[$period] = [
                'current' => (int) ($totals[$current->toDateString()] ?? 0),
                'previous' => (int) ($totals[$previous->toDateString()] ?? 0),
            ];
        }

        return $summary;
    }

    private function monthlyActiveUsers(): array
    {
        $first = ActiveUserCounter::periodStart('month')->subMonths(11);

        $totals = $this->platformCounters()
            ->where('metric', ActiveUserCounter::metric('month'))
            ->where('date', '>=', $first->toDateString())
            ->pluck('total', 'date');

        $months = [];
        for ($month = $first; $month->lte(CarbonImmutable::now()); $month = $month->addMonth()) {
            $months[] = [
                'month' => $month->format('Y-m'),
                'total' => (int) ($totals[$month->toDateString()] ?? 0),
            ];
        }

        return $months;
    }

    /**
     * Totals for the selected window alongside the same-length window before it.
     */
    private function activity(CarbonImmutable $from, CarbonImmutable $to, int $days): array
    {
        $previousFrom = $from->subDays($days);

        $inRange = fn ($query, string $column) => fn (CarbonImmutable $start, CarbonImmutable $end) => (clone $query)
            ->where($column, '>=', $start)
            ->where($column, '<', $end)
            ->count();

        $metrics = [
            'signups' => ['New sign-ups', $inRange(User::query(), 'created_at')],
            'trips' => ['Trips logged', $inRange(Trip::query(), 'created_at')],
            'cavers' => ['Cavers on logged trips', fn (CarbonImmutable $start, CarbonImmutable $end) => DB::table('trip_user')
                ->join('trips', 'trips.id', '=', 'trip_user.trip_id')
                ->where('trips.created_at', '>=', $start)
                ->where('trips.created_at', '<', $end)
                ->distinct()
                ->count('trip_user.user_id')],
            'medals' => ['Medals earned', $inRange(DB::table('medal_user'), 'awarded_at')],
            'collections' => ['Collections created', $inRange(Collection::query(), 'created_at')],
            'suggested_edits' => ['Suggested edits', $inRange(SuggestedEdit::query(), 'created_at')],
            'bookings' => ['Permit bookings', $inRange(Booking::query(), 'created_at')],
            'callouts' => ['Callouts', $inRange(Callout::query(), 'created_at')],
        ];

        return collect($metrics)->map(fn (array $metric, string $key) => [
            'key' => $key,
            'label' => $metric[0],
            'current' => $metric[1]($from, $to),
            'previous' => $metric[1]($previousFrom, $from),
        ])->values()->all();
    }

    private function countPerDay(Builder $query, string $column, CarbonImmutable $from): array
    {
        return $query
            ->where($column, '>=', $from)
            ->selectRaw("DATE({$column}) as day, COUNT(*) as total")
            ->groupBy('day')
            ->pluck('total', 'day')
            ->all();
    }

    /**
     * @param  list<string>  $labels
     * @param  array<string, int|string>  $totals  keyed by Y-m-d
     * @return list<int>
     */
    private function alignTo(array $labels, array $totals): array
    {
        return array_map(fn (string $date) => (int) ($totals[$date] ?? 0), $labels);
    }
}
