<?php

namespace Tests\Feature\Policies;

use App\Models\Organization\Organization;
use App\Models\User\User;
use App\Policies\UserPolicy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\SeedsRoleUsers;
use Tests\TestCase;

/**
 * UserPolicy against the real seeded roles. Remember User::hasPermission() passes everything for
 * organization_owner and admin, and super_admin only holds the permission list in SystemRoleSeeder.
 */
class UserPolicyTest extends TestCase
{
    use RefreshDatabase;
    use SeedsRoleUsers;

    private UserPolicy $policy;

    private Organization $org;

    private Organization $otherOrg;

    /** @var array<string, User> */
    private array $users;

    private User $roleless;

    private User $target;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedSystemRoles();
        $this->policy = new UserPolicy;
        [$this->org] = $this->makeOrgWithTeam();
        [$this->otherOrg] = $this->makeOrgWithTeam();
        $this->users = $this->makeUsersForEveryRole($this->org);
        $this->roleless = User::factory()->create(['organization_id' => $this->org->id, 'is_active' => true]);
        $this->users['(no role)'] = $this->roleless;
        $this->target = $this->users['employee'];
    }

    private function outsider(string $slug): User
    {
        return $this->makeRoleUser($slug, $this->otherOrg);
    }

    public function test_view_any_allowed_for_every_seeded_role_denied_for_roleless_user(): void
    {
        $allowed = $this->seededRoleSlugs;
        $this->assertAllowedOnly('viewAny', $this->users, fn ($u) => $this->policy->viewAny($u), $allowed);
    }

    public function test_view_user(): void
    {
        $this->assertAllowedOnly('viewUser(employee)', array_diff_key($this->users, ['employee' => 1]),
            fn ($u) => $this->policy->viewUser($u, $this->target), $this->seededRoleSlugs);

        // Everyone can view their own profile, even with no role at all
        $this->assertTrue($this->policy->viewUser($this->roleless, $this->roleless));
        $this->assertTrue($this->policy->viewUser($this->target, $this->target));
        // A same-org roleless user cannot view somebody else
        $this->assertFalse($this->policy->viewUser($this->roleless, $this->target));
    }

    public function test_view_user_denies_other_org_even_for_owner(): void
    {
        $this->assertFalse($this->policy->viewUser($this->outsider('organization_owner'), $this->target));
        $this->assertFalse($this->policy->viewUser($this->outsider('admin'), $this->target));
    }

    public function test_create(): void
    {
        $this->assertAllowedOnly('create', $this->users, fn ($u) => $this->policy->create($u),
            ['super_admin', 'organization_owner', 'admin', 'manager']);
    }

    public function test_create_denied_when_org_user_limit_reached(): void
    {
        $this->org->update(['settings' => ['limits' => ['max_users' => 1]]]);
        $this->assertFalse($this->policy->create($this->users['organization_owner']->fresh()));
    }

    public function test_edit_user(): void
    {
        $this->assertAllowedOnly('editUser(employee)', array_diff_key($this->users, ['employee' => 1]),
            fn ($u) => $this->policy->editUser($u, $this->target), ['super_admin', 'organization_owner', 'admin']);

        // Own profile is always editable
        $this->assertTrue($this->policy->editUser($this->roleless, $this->roleless));
        $this->assertTrue($this->policy->editUser($this->target, $this->target));
    }

    public function test_edit_user_hierarchy_protects_owners_and_admins(): void
    {
        $delegate = $this->makeRoleUser('manager', $this->org, null, ['permissions' => ['users.edit']]);
        $this->assertTrue($this->policy->editUser($delegate, $this->target));
        $this->assertFalse($this->policy->editUser($delegate, $this->users['admin']), 'delegate must not edit an admin');
        $this->assertFalse($this->policy->editUser($delegate, $this->users['organization_owner']), 'delegate must not edit an owner');

        $this->assertTrue($this->policy->editUser($this->users['admin'], $this->users['admin']));
        $this->assertFalse($this->policy->editUser($this->users['admin'], $this->users['organization_owner']), 'admin must not edit an owner');
        $this->assertTrue($this->policy->editUser($this->users['organization_owner'], $this->users['admin']));
    }

    public function test_edit_user_denies_other_org(): void
    {
        $this->assertFalse($this->policy->editUser($this->outsider('organization_owner'), $this->target));
        $this->assertFalse($this->policy->editUser($this->outsider('admin'), $this->target));
    }

    public function test_delete(): void
    {
        $this->assertAllowedOnly('delete(employee)', array_diff_key($this->users, ['employee' => 1]),
            fn ($u) => $this->policy->delete($u, $this->target), ['super_admin', 'organization_owner', 'admin']);
        $this->assertFalse($this->policy->delete($this->target, $this->target));
    }

    public function test_delete_hierarchy(): void
    {
        $owner = $this->users['organization_owner'];
        $admin = $this->users['admin'];
        $this->assertFalse($this->policy->delete($owner, $owner), 'nobody deletes self');
        $this->assertFalse($this->policy->delete($admin, $owner), 'organization owners are undeletable');
        $this->assertFalse($this->policy->delete($admin, $this->makeRoleUser('admin', $this->org)), 'only owners delete admins');
        $this->assertTrue($this->policy->delete($owner, $admin));
    }

    public function test_delete_denies_other_org(): void
    {
        $this->assertFalse($this->policy->delete($this->outsider('organization_owner'), $this->target));
    }

    public function test_deactivate_and_reactivate(): void
    {
        $others = array_diff_key($this->users, ['employee' => 1]);
        $allowed = ['super_admin', 'organization_owner', 'admin'];
        $this->assertAllowedOnly('deactivateUser', $others, fn ($u) => $this->policy->deactivateUser($u, $this->target), $allowed);
        $this->assertAllowedOnly('reactivateUser', $others, fn ($u) => $this->policy->reactivateUser($u, $this->target), $allowed);
        $this->assertAllowedOnly('manageUserStatus', $others, fn ($u) => $this->policy->manageUserStatus($u, $this->target), $allowed);

        $this->assertFalse($this->policy->deactivateUser($this->users['admin'], $this->users['admin']), 'cannot deactivate self');
        $this->assertFalse($this->policy->deactivateUser($this->users['admin'], $this->users['organization_owner']));
        $this->assertFalse($this->policy->deactivateUser($this->users['admin'], $this->makeRoleUser('admin', $this->org)));
        $this->assertTrue($this->policy->deactivateUser($this->users['organization_owner'], $this->users['admin']));
    }

    public function test_deactivate_and_reactivate_deny_other_org(): void
    {
        $owner = $this->outsider('organization_owner');
        $this->assertFalse($this->policy->deactivateUser($owner, $this->target));
        $this->assertFalse($this->policy->reactivateUser($owner, $this->target));
        $this->assertFalse($this->policy->manageUserStatus($owner, $this->target));
    }

    public function test_reset_user_password(): void
    {
        $this->assertAllowedOnly('resetUserPassword', array_diff_key($this->users, ['employee' => 1]),
            fn ($u) => $this->policy->resetUserPassword($u, $this->target), ['super_admin', 'organization_owner', 'admin']);
        $this->assertFalse($this->policy->resetUserPassword($this->users['admin'], $this->users['admin']), 'self reset goes through the profile flow');
        $this->assertFalse($this->policy->resetUserPassword($this->users['admin'], $this->users['organization_owner']));
        $this->assertTrue($this->policy->resetUserPassword($this->users['organization_owner'], $this->users['admin']));
        $this->assertFalse($this->policy->resetUserPassword($this->outsider('organization_owner'), $this->target));
    }

    public function test_manage_user_teams(): void
    {
        // users.manage_teams is held by no seeded role, so only the owner/admin role bypass works
        $this->assertAllowedOnly('manageUserTeams', array_diff_key($this->users, ['employee' => 1]),
            fn ($u) => $this->policy->manageUserTeams($u, $this->target), ['organization_owner', 'admin']);
        $this->assertFalse($this->policy->manageUserTeams($this->users['admin'], $this->users['admin']));
        $this->assertFalse($this->policy->manageUserTeams($this->users['admin'], $this->users['organization_owner']));
        $this->assertFalse($this->policy->manageUserTeams($this->outsider('organization_owner'), $this->target));
    }

    public function test_view_user_activity(): void
    {
        $this->assertAllowedOnly('viewUserActivity', array_diff_key($this->users, ['employee' => 1]),
            fn ($u) => $this->policy->viewUserActivity($u, $this->target), ['super_admin', 'organization_owner', 'admin']);
        $this->assertTrue($this->policy->viewUserActivity($this->target, $this->target), 'own activity');
        $this->assertFalse($this->policy->viewUserActivity($this->outsider('organization_owner'), $this->target));
    }

    public function test_impersonate_is_owner_only(): void
    {
        $this->assertAllowedOnly('impersonate', array_diff_key($this->users, ['employee' => 1]),
            fn ($u) => $this->policy->impersonate($u, $this->target), ['organization_owner']);
        $owner = $this->users['organization_owner'];
        $this->assertFalse($this->policy->impersonate($owner, $owner));
        $this->assertFalse($this->policy->impersonate($owner, $this->makeRoleUser('organization_owner', $this->org)));
        $this->assertFalse($this->policy->impersonate($this->outsider('organization_owner'), $this->target));
    }

    public function test_bulk_actions(): void
    {
        $this->assertAllowedOnly('bulkActions', $this->users, fn ($u) => $this->policy->bulkActions($u),
            ['super_admin', 'organization_owner', 'admin']);
    }

    public function test_policy_is_resolved_for_user_model_via_gate(): void
    {
        $this->assertFalse($this->users['lister']->can('editUser', $this->target));
        $this->assertTrue($this->users['lister']->can('viewUser', $this->target));
        $this->assertFalse($this->users['lister']->can('viewUser', $this->outsider('employee')));
    }
}
