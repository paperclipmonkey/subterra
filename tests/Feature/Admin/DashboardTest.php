<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Models\ApiInteraction;
use App\Models\Cave;
use App\Models\CaveSystem;
use App\Models\Club;
use App\Models\Collection;
use App\Models\Trip;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class DashboardTest extends TestCase
{
    use RefreshDatabase;

    #[\PHPUnit\Framework\Attributes\Test]
    public function it_returns_popular_records_with_identifiers()
    {
        $admin = User::factory()->admin()->create();

        $system = CaveSystem::create([
            'name' => 'Test System',
            'slug' => 'test-system',
            'length' => 100,
            'vertical_range' => 50,
        ]);

        $cave = Cave::create([
            'name' => 'Test Cave',
            'slug' => 'test-cave-slug',
            'cave_system_id' => $system->id,
            'location_name' => 'Test Loc',
            'location_country' => 'Test Country',
            'location_lat' => 0,
            'location_lng' => 0,
            'location_alt' => 0,
        ]);

        $trip = Trip::factory()->create([
            'cave_system_id' => $system->id,
            'entrance_cave_id' => $cave->id,
            'exit_cave_id' => $cave->id,
        ]);

        $collection = Collection::create([
            'name' => 'Test Collection',
            'slug' => 'test-collection-slug',
            'user_id' => $admin->id,
        ]);

        $page = \App\Models\Page::create([
            'title' => 'Test Page',
            'slug' => 'test-page-slug',
            'content' => 'Test Content',
            'user_id' => $admin->id,
        ]);

        // Create interactions
        ApiInteraction::create(['trackable_type' => Cave::class, 'trackable_id' => $cave->id, 'created_at' => now()]);
        ApiInteraction::create(['trackable_type' => Trip::class, 'trackable_id' => $trip->id, 'created_at' => now()]);
        ApiInteraction::create(['trackable_type' => Collection::class, 'trackable_id' => $collection->id, 'created_at' => now()]);
        ApiInteraction::create(['trackable_type' => \App\Models\Page::class, 'trackable_id' => $page->id, 'created_at' => now()]);

        $response = $this->actingAs($admin, 'sanctum')->getJson('/api/admin/dashboard/popular-records');

        $response->assertOk();
        $response->assertJsonCount(4, 'data');

        $data = $response->json('data');

        foreach ($data as $record) {
            if ($record['type'] === 'Cave') {
                $this->assertEquals($cave->slug, $record['identifier']);
            } elseif ($record['type'] === 'Trip') {
                $this->assertEquals($trip->short_id, $record['identifier']);
            } elseif ($record['type'] === 'Collection') {
                $this->assertEquals($collection->slug, $record['identifier']);
            } elseif ($record['type'] === 'Page') {
                $this->assertEquals($page->slug, $record['identifier']);
                $this->assertEquals($page->title, $record['name']);
            }
        }
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function it_tracks_page_interactions()
    {
        $admin = User::factory()->admin()->create();
        $page = \App\Models\Page::create([
            'title' => 'Tracking Test Page',
            'slug' => 'tracking-test-page',
            'content' => 'Content',
            'user_id' => $admin->id,
        ]);

        // Hit the public page route
        $response = $this->getJson("/api/pages/{$page->slug}");
        $response->assertOk();

        // Verify interaction was created
        $this->assertDatabaseHas('api_interactions', [
            'trackable_type' => \App\Models\Page::class,
            'trackable_id' => $page->id,
        ]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function popular_records_only_count_the_last_30_days()
    {
        $admin = User::factory()->admin()->create();
        $recent = Collection::create(['name' => 'Recent', 'slug' => 'recent', 'user_id' => $admin->id]);
        $old = Collection::create(['name' => 'Old', 'slug' => 'old', 'user_id' => $admin->id]);

        ApiInteraction::create(['trackable_type' => Collection::class, 'trackable_id' => $recent->id, 'created_at' => now()]);
        foreach (range(1, 3) as $i) {
            ApiInteraction::create(['trackable_type' => Collection::class, 'trackable_id' => $old->id, 'created_at' => now()->subDays(60)]);
        }

        $response = $this->actingAs($admin, 'sanctum')->getJson('/api/admin/dashboard/popular-records');

        $response->assertOk();
        $this->assertSame(['Recent'], array_column($response->json('data'), 'name'));
        $this->assertSame(1, $response->json('data.0.total_interactions'));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function it_counts_each_active_user_once_per_day_week_and_month()
    {
        $this->travelTo('2026-12-02 10:00'); // a Wednesday
        $alice = User::factory()->create();
        $bob = User::factory()->create();

        $this->actingAs($alice, 'sanctum')->getJson('/api/users/me')->assertOk();
        $this->actingAs($alice, 'sanctum')->getJson('/api/users/me')->assertOk();
        $this->actingAs($bob, 'sanctum')->getJson('/api/users/me')->assertOk();

        $this->assertCounter('active_users_day', '2026-12-02', 2);
        $this->assertCounter('active_users_week', '2026-11-30', 2);
        $this->assertCounter('active_users_month', '2026-12-01', 2);

        $this->travelTo('2026-12-03 09:00');
        $this->actingAs($alice, 'sanctum')->getJson('/api/users/me')->assertOk();

        $this->assertCounter('active_users_day', '2026-12-03', 1);
        $this->assertCounter('active_users_week', '2026-11-30', 2);
        $this->assertCounter('active_users_month', '2026-12-01', 2);

        $this->travelTo('2026-12-07 09:00'); // next Monday
        $this->actingAs($alice, 'sanctum')->getJson('/api/users/me')->assertOk();

        $this->assertCounter('active_users_week', '2026-12-07', 1);
        $this->assertCounter('active_users_month', '2026-12-01', 2);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function platform_admins_are_not_counted_as_active_users()
    {
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin, 'sanctum')->getJson('/api/users/me')->assertOk();

        $this->assertDatabaseCount('usage_counters', 0);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function it_returns_usage_metrics()
    {
        $this->travelTo('2026-12-02 10:00');
        $admin = User::factory()->admin()->create();
        $caver = User::factory()->create();
        $this->actingAs($caver, 'sanctum')->getJson('/api/users/me')->assertOk();

        $trip = Trip::factory()->create();
        $trip->participants()->attach($caver->id);
        Trip::factory()->create(['created_at' => now()->subDays(40)]);

        $response = $this->actingAs($admin, 'sanctum')->getJson('/api/admin/dashboard/usage?days=30');

        $response->assertOk()
            ->assertJsonPath('tracking_since', '2026-12-02')
            ->assertJsonPath('active_users.day', ['current' => 1, 'previous' => 0])
            ->assertJsonPath('active_users.month', ['current' => 1, 'previous' => 0])
            ->assertJsonCount(30, 'labels')
            ->assertJsonPath('labels.29', '2026-12-02')
            ->assertJsonPath('series.active_users.29', 1)
            ->assertJsonPath('series.trips.29', 1)
            ->assertJsonPath('monthly_active_users.11', ['month' => '2026-12', 'total' => 1]);

        $activity = collect($response->json('activity'))->keyBy('key');
        $this->assertSame(1, $activity['trips']['current']);
        $this->assertSame(1, $activity['trips']['previous']);
        $this->assertSame(1, $activity['cavers']['current']);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function usage_metrics_are_restricted_to_platform_admins()
    {
        $this->actingAs(User::factory()->dataAdmin()->create(), 'sanctum')
            ->getJson('/api/admin/dashboard/usage')
            ->assertForbidden();
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function it_counts_active_members_per_club_once_a_month()
    {
        $this->travelTo('2026-12-02 10:00');
        $club = Club::factory()->create();
        $pending = Club::factory()->create();
        $member = User::factory()->create();
        $club->users()->attach($member->id, ['status' => 'approved']);
        $pending->users()->attach($member->id, ['status' => 'pending']);

        $this->actingAs($member, 'sanctum')->getJson('/api/users/me')->assertOk();
        $this->travelTo('2026-12-03 10:00');
        $this->actingAs($member, 'sanctum')->getJson('/api/users/me')->assertOk();

        $this->assertSame(1, (int) DB::table('usage_counters')->where('club_id', $club->id)->value('total'));
        $this->assertSame(0, DB::table('usage_counters')->where('club_id', $pending->id)->count());
        $this->assertCounter('active_users_month', '2026-12-01', 1);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function it_ranks_clubs_and_withholds_small_active_member_counts()
    {
        $this->travelTo('2026-12-02 10:00');
        $admin = User::factory()->admin()->create();
        $busy = Club::factory()->create(['name' => 'Busy', 'is_active' => true]);
        $small = Club::factory()->create(['name' => 'Small', 'is_active' => true]);
        Club::factory()->create(['name' => 'Gone', 'is_active' => false]);

        foreach (User::factory()->count(3)->create() as $i => $caver) {
            $busy->users()->attach($caver->id, ['status' => 'approved', 'approved_at' => now()->subDays(40 - $i * 20)]);
            $this->actingAs($caver, 'sanctum')->getJson('/api/users/me')->assertOk();
        }
        $loner = User::factory()->create();
        $small->users()->attach($loner->id, ['status' => 'approved']);
        $this->actingAs($loner, 'sanctum')->getJson('/api/users/me')->assertOk();

        $trip = Trip::factory()->create();
        $trip->participants()->attach($busy->users()->first()->id);
        $this->actingAs($loner, 'sanctum')->getJson("/api/clubs/{$busy->slug}")->assertOk();

        $response = $this->actingAs($admin, 'sanctum')->getJson('/api/admin/dashboard/clubs?days=30');

        $response->assertOk();
        $this->assertSame(['Busy', 'Small'], array_column($response->json('data'), 'name'));
        $this->assertSame([
            'members' => 3,
            'new_members' => 2,
            'trips_logged' => 1,
            'views' => 1,
            'active_members' => 3,
            'active_members_last_month' => 0,
        ], collect($response->json('data.0'))->only(['members', 'new_members', 'trips_logged', 'views', 'active_members', 'active_members_last_month'])->all());
        $this->assertNull($response->json('data.1.active_members'));
    }

    private function assertCounter(string $metric, string $date, int $total): void
    {
        $this->assertSame($total, (int) DB::table('usage_counters')->where('metric', $metric)->whereDate('date', $date)->value('total'));
    }
}
