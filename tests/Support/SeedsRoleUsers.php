<?php

namespace Tests\Support;

use App\Models\Organization\Organization;
use App\Models\Organization\Team;
use App\Models\System\OnboardingProgress;
use App\Models\User\Role;
use App\Models\User\User;
use Database\Seeders\Production\SystemRoleSeeder;
use PHPUnit\Framework\Assert;

/**
 * Builds users holding the REAL production system roles (SystemRoleSeeder), not invented permission lists.
 */
trait SeedsRoleUsers
{
    /** Every slug SystemRoleSeeder defines. */
    protected array $seededRoleSlugs = [
        'super_admin', 'organization_owner', 'admin', 'manager', 'buyer', 'sourcing_specialist',
        'fulfillment_manager', 'lister', 'listing_specialist', 'shipper', 'support_agent', 'employee',
    ];

    protected function seedSystemRoles(): void
    {
        $this->seed(SystemRoleSeeder::class);
    }

    protected function makeOrgWithTeam(): array
    {
        $org = Organization::factory()->create(['status' => 'active']);
        // New orgs default to max_users=10 / max_teams=5, which a one-user-per-role fixture would exceed
        $settings = $org->settings ?? [];
        $settings['limits']['max_users'] = 1000;
        $settings['limits']['max_teams'] = 1000;
        $org->update(['settings' => $settings]);
        $team = Team::factory()->create(['organization_id' => $org->id]);

        return [$org, $team];
    }

    protected function makeRoleUser(string $slug, Organization $org, ?Team $team = null, array $attrs = []): User
    {
        $team ??= Team::factory()->create(['organization_id' => $org->id]);
        $role = Role::where('slug', $slug)->whereNull('organization_id')->firstOrFail();

        $user = User::factory()->create(array_merge([
            'organization_id' => $org->id,
            'current_team_id' => $team->id,
            'is_active' => true,
        ], $attrs));
        $user->roles()->attach($role->id, ['organization_id' => $org->id, 'team_id' => null]);
        $team->users()->attach($user->id, ['role' => 'member']);
        OnboardingProgress::create([
            'user_id' => $user->id,
            'organization_id' => $org->id,
            'started_at' => now()->subHour(),
            'completed_at' => now(),
            'current_step' => 'completed',
            'steps_completed' => ['welcome', 'profile', 'organization', 'team'],
        ]);

        return $user;
    }

    /** One user per seeded role slug, all in $org. */
    protected function makeUsersForEveryRole(Organization $org, ?Team $team = null, array $slugs = []): array
    {
        $users = [];
        foreach ($slugs ?: $this->seededRoleSlugs as $slug) {
            $users[$slug] = $this->makeRoleUser($slug, $org, $team);
        }

        return $users;
    }

    /**
     * Assert $check($user) is true for every slug in $allowed and false for every other user in $users.
     *
     * @param  array<string, User>  $users
     * @param  array<int, string>  $allowed
     */
    protected function assertAllowedOnly(string $label, array $users, callable $check, array $allowed): void
    {
        foreach ($users as $slug => $user) {
            $result = (bool) $check($user);
            if (in_array($slug, $allowed, true)) {
                Assert::assertTrue($result, "$label: role [$slug] should be ALLOWED");
            } else {
                Assert::assertFalse($result, "$label: role [$slug] should be DENIED");
            }
        }
    }
}
