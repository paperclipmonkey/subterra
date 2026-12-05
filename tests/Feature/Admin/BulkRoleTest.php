<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Models\Club;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Bulk grant/revoke of feature-access roles, used by the admin users page to
 * switch a feature (callouts, Pip) on or off for a whole club at once.
 */
class BulkRoleTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function it_grants_callout_access_to_every_member_of_a_club(): void
    {
        $admin = User::factory()->admin()->create();
        $club = Club::factory()->create();
        $members = User::factory()->count(3)->create();
        foreach ($members as $member) {
            $club->users()->attach($member->id, ['status' => 'approved']);
        }
        $outsider = User::factory()->create();

        // One member already has access, so only two are newly granted.
        $members[0]->assignRole('callout_access');

        $response = $this->actingAs($admin)
            ->putJson('/api/admin/users/bulk-role/callout_access', [
                'user_ids' => $members->pluck('id')->all(),
                'grant' => true,
            ])
            ->assertOk()
            ->assertJsonPath('changed', 2)
            ->assertJsonPath('skipped', 0)
            ->assertJsonCount(3, 'data');

        $this->assertEqualsCanonicalizing(
            ['id', 'name', 'email', 'photo', 'clubs', 'roles', 'created_at'],
            array_keys($response->json('data.0')),
        );

        foreach ($members as $member) {
            $this->assertTrue($member->fresh()->hasRole('callout_access'));
        }
        $this->assertFalse($outsider->fresh()->hasRole('callout_access'));
    }

    #[Test]
    public function it_revokes_a_feature_role_in_bulk(): void
    {
        $admin = User::factory()->admin()->create();
        $users = User::factory()->count(2)->create();
        $users->each->assignRole('pip_access');
        $untouched = User::factory()->withPipAccess()->create();

        $this->actingAs($admin)
            ->putJson('/api/admin/users/bulk-role/pip_access', [
                'user_ids' => $users->pluck('id')->all(),
                'grant' => false,
            ])
            ->assertOk()
            ->assertJsonPath('changed', 2);

        foreach ($users as $user) {
            $this->assertFalse($user->fresh()->hasRole('pip_access'));
        }
        $this->assertTrue($untouched->fresh()->hasRole('pip_access'));
    }

    #[Test]
    public function the_acting_admin_and_unknown_ids_are_skipped(): void
    {
        $admin = User::factory()->admin()->create();
        $user = User::factory()->create();

        $this->actingAs($admin)
            ->putJson('/api/admin/users/bulk-role/callout_access', [
                'user_ids' => [$admin->id, $user->id, 'no-such-user'],
                'grant' => true,
            ])
            ->assertOk()
            ->assertJsonPath('changed', 1)
            ->assertJsonPath('skipped', 2)
            ->assertJsonCount(1, 'data');

        $this->assertFalse($admin->fresh()->hasRole('callout_access'));
        $this->assertTrue($user->fresh()->hasRole('callout_access'));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function nonBulkRoles(): array
    {
        return [
            'platform admin' => ['platform_admin'],
            'data admin' => ['data_admin'],
            'duty officer' => ['duty_officer'],
            'access officer' => ['access_officer'],
            'unknown' => ['made_up_role'],
        ];
    }

    #[Test]
    #[DataProvider('nonBulkRoles')]
    public function authority_roles_cannot_be_assigned_in_bulk(string $role): void
    {
        $admin = User::factory()->admin()->create();
        $user = User::factory()->create();

        $this->actingAs($admin)
            ->putJson("/api/admin/users/bulk-role/{$role}", [
                'user_ids' => [$user->id],
                'grant' => true,
            ])
            ->assertStatus(422);

        $this->assertFalse($user->fresh()->hasRole($role));
    }

    #[Test]
    public function it_validates_the_payload(): void
    {
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)
            ->putJson('/api/admin/users/bulk-role/callout_access', [])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['user_ids', 'grant']);
    }

    #[Test]
    public function only_platform_admins_may_bulk_assign(): void
    {
        $user = User::factory()->create();

        foreach ([User::factory()->create(), User::factory()->dataAdmin()->create(), User::factory()->dutyOfficer()->create()] as $actor) {
            $this->actingAs($actor)
                ->putJson('/api/admin/users/bulk-role/callout_access', [
                    'user_ids' => [$user->id],
                    'grant' => true,
                ])
                ->assertForbidden();
        }

        $this->assertFalse($user->fresh()->hasRole('callout_access'));
    }

    #[Test]
    public function guests_are_rejected(): void
    {
        $this->putJson('/api/admin/users/bulk-role/callout_access', [
            'user_ids' => ['x'],
            'grant' => true,
        ])->assertUnauthorized();
    }
}
