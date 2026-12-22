<?php

namespace Tests\Feature\Security;

use App\Models\Organization\Organization;
use App\Models\Organization\Team;
use App\Models\User\Role;
use App\Models\User\User;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Support\AssertsAudits;
use Tests\Support\SeedsRoleUsers;
use Tests\TestCase;

/**
 * Mobile role-definition API (Api\RoleController) plus the cross-cutting guards:
 * super_admin across organizations, mobile self-edit, and legacy custom roles that carry restricted
 * permissions or an inflated level. Real seeded roles; the api.permission middleware stays log-only.
 */
class RoleApiHardeningTest extends TestCase
{
    use AssertsAudits;
    use RefreshDatabase;
    use SeedsRoleUsers;

    private Organization $org;

    private Team $team;

    private Organization $otherOrg;

    private Team $otherTeam;

    /** @var array<string, User> */
    private array $users;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(ValidateCsrfToken::class);
        $this->seedSystemRoles();
        [$this->org, $this->team] = $this->makeOrgWithTeam();
        [$this->otherOrg, $this->otherTeam] = $this->makeOrgWithTeam();
        $this->users = $this->makeUsersForEveryRole($this->org, $this->team);
    }

    private function customRole(array $permissions, array $extra = []): Role
    {
        return Role::create(array_merge([
            'name' => 'Custom '.uniqid(),
            'slug' => 'custom-'.uniqid(),
            'organization_id' => $this->org->id,
            'permissions' => $permissions,
            'is_active' => true,
            'is_default' => false,
            'is_system' => false,
            'level' => 50,
        ], $extra));
    }

    /** A user in $org whose only role is the given org custom role. */
    private function userWithRole(Role $role, ?Organization $org = null): User
    {
        $org ??= $this->org;
        $team = $org->id === $this->org->id ? $this->team : $this->otherTeam;
        $user = User::factory()->create(['organization_id' => $org->id, 'current_team_id' => $team->id, 'is_active' => true]);
        $user->roles()->attach($role->id, ['organization_id' => $org->id, 'team_id' => null]);
        $team->users()->attach($user->id, ['role' => 'member']);

        return $user;
    }

    private function api(User $user): void
    {
        Sanctum::actingAs($user, ['*']);
    }

    // ------------------------------------------------------------------ CRITICAL: api/roles

    public function test_custom_role_holder_cannot_escalate_own_role_via_update(): void
    {
        $role = $this->customRole(['roles.edit', 'inventory.view']);
        $attacker = $this->userWithRole($role);
        $this->api($attacker);

        $this->putJson("/api/roles/{$role->id}", ['permissions' => ['*', 'admin.access', 'roles.edit_system'], 'level' => 99999])
            ->assertStatus(422);

        $role->refresh();
        $this->assertSame(['roles.edit', 'inventory.view'], $role->permissions);
        $this->assertSame(50, (int) $role->level);
        $this->assertNotContains('*', $attacker->fresh()->getEffectivePermissions());
        $this->assertLessThan(1000, $attacker->fresh()->highestRoleLevel());
    }

    public function test_level_input_is_ignored_on_update_and_store(): void
    {
        $role = $this->customRole(['inventory.view']);
        $this->api($this->users['admin']);

        $this->putJson("/api/roles/{$role->id}", ['description' => 'changed', 'level' => 99999])->assertOk();
        $this->assertSame(50, (int) $role->fresh()->level);

        $this->postJson('/api/roles', ['name' => 'Floor Lead', 'permissions' => ['inventory.view'], 'level' => 99999])->assertCreated();
        $created = Role::where('name', 'Floor Lead')->firstOrFail();
        $this->assertLessThan(900, (int) $created->level);
    }

    public function test_admin_cannot_raise_an_accomplice_role_above_the_owner(): void
    {
        $role = $this->customRole(['inventory.view']);
        $accomplice = $this->userWithRole($role);
        $this->api($this->users['admin']);

        $this->putJson("/api/roles/{$role->id}", ['level' => 99999, 'permissions' => ['inventory.view']])->assertOk();

        $this->assertLessThan($this->users['organization_owner']->highestRoleLevel(), $accomplice->fresh()->highestRoleLevel());
    }

    public function test_restricted_permissions_cannot_be_granted_via_store_or_permissions_endpoint(): void
    {
        $role = $this->customRole(['inventory.view']);
        $this->api($this->users['admin']);

        foreach (['*', 'roles.edit_system'] as $permission) {
            $this->postJson('/api/roles', ['name' => "Bad {$permission}", 'permissions' => [$permission]])->assertStatus(422);
            $this->postJson("/api/roles/{$role->id}/permissions", ['permissions' => ['inventory.view', $permission]])->assertStatus(422);
        }
        $this->assertSame(['inventory.view'], $role->fresh()->permissions);
        $this->assertDatabaseMissing('roles', ['name' => 'Bad *']);
    }

    public function test_super_admin_may_grant_restricted_permissions(): void
    {
        $role = $this->customRole(['inventory.view']);
        $this->api($this->users['super_admin']);

        $this->postJson("/api/roles/{$role->id}/permissions", ['permissions' => ['inventory.view', 'admin.access']])->assertOk();
        $this->assertContains('admin.access', $role->fresh()->permissions);
    }

    public function test_reserved_role_names_are_rejected(): void
    {
        $role = $this->customRole(['inventory.view']);
        $this->api($this->users['admin']);

        $this->postJson('/api/roles', ['name' => 'Admin', 'permissions' => []])->assertStatus(422);
        $this->postJson('/api/roles', ['name' => 'Organization Owner', 'permissions' => []])->assertStatus(422);
        $this->putJson("/api/roles/{$role->id}", ['name' => 'Super Admin'])->assertStatus(422);
        $this->assertNotSame('Super Admin', $role->fresh()->name);
    }

    public function test_roles_without_role_rights_cannot_write_roles(): void
    {
        $role = $this->customRole(['inventory.view']);

        foreach (['manager', 'buyer', 'lister', 'shipper', 'employee'] as $slug) {
            $this->api($this->users[$slug]);
            $this->postJson('/api/roles', ['name' => "By {$slug}", 'permissions' => []])->assertForbidden();
            $this->putJson("/api/roles/{$role->id}", ['description' => 'x'])->assertForbidden();
            $this->postJson("/api/roles/{$role->id}/permissions", ['permissions' => ['inventory.edit']])->assertForbidden();
            $this->deleteJson("/api/roles/{$role->id}")->assertForbidden();
        }
        $this->assertNotSoftDeleted('roles', ['id' => $role->id]);
        $this->assertSame(['inventory.view'], $role->fresh()->permissions);
    }

    public function test_cannot_touch_system_or_foreign_roles(): void
    {
        $foreign = $this->customRole(['inventory.view'], ['organization_id' => $this->otherOrg->id]);
        $system = Role::where('slug', 'employee')->whereNull('organization_id')->firstOrFail();

        foreach (['organization_owner', 'admin'] as $slug) {
            $this->api($this->users[$slug]);
            $this->putJson("/api/roles/{$foreign->id}", ['description' => 'x'])->assertNotFound();
            $this->postJson("/api/roles/{$foreign->id}/permissions", ['permissions' => ['inventory.view']])->assertNotFound();
            $this->deleteJson("/api/roles/{$foreign->id}")->assertNotFound();
            $this->putJson("/api/roles/{$system->id}", ['description' => 'x'])->assertStatus(422);
            $this->postJson("/api/roles/{$system->id}/permissions", ['permissions' => ['inventory.view']])->assertStatus(422);
            $this->deleteJson("/api/roles/{$system->id}")->assertStatus(422);
        }
        $this->assertSame(['inventory.view'], $foreign->fresh()->permissions);
    }

    public function test_editor_cannot_add_permissions_to_a_role_they_hold(): void
    {
        $role = $this->customRole(['roles.edit', 'roles.manage_permissions']);
        $holder = $this->userWithRole($role);
        $holder->update(['permissions' => ['inventory.edit']]);
        $this->api($holder);

        // inventory.edit is something the editor holds directly, but handing it to their own role raises the role
        $this->postJson("/api/roles/{$role->id}/permissions", ['permissions' => ['roles.edit', 'roles.manage_permissions', 'inventory.edit']])
            ->assertStatus(422);
        $this->putJson("/api/roles/{$role->id}", ['permissions' => ['roles.edit', 'roles.manage_permissions', 'inventory.edit']])
            ->assertStatus(422);

        // removing permissions from their own role is still fine
        $this->postJson("/api/roles/{$role->id}/permissions", ['permissions' => ['roles.edit', 'roles.manage_permissions']])->assertOk();
    }

    public function test_role_in_use_cannot_be_deleted_and_unused_role_delete_is_audited(): void
    {
        $used = $this->customRole(['inventory.view']);
        $this->userWithRole($used);
        $unused = $this->customRole(['inventory.view']);
        $this->api($this->users['admin']);

        $this->deleteJson("/api/roles/{$used->id}")->assertStatus(422);
        $this->assertNotSoftDeleted('roles', ['id' => $used->id]);

        $this->deleteJson("/api/roles/{$unused->id}")->assertOk();
        $this->assertSoftDeleted('roles', ['id' => $unused->id]);
        $log = $this->assertAudited('role.deleted', $this->users['admin']);
        $this->assertSame('security', $log->category);
        $this->assertSame('warning', $log->severity);
    }

    public function test_role_writes_are_audited_as_security_warnings(): void
    {
        $this->api($this->users['admin']);

        $this->postJson('/api/roles', ['name' => 'Audit Me', 'permissions' => ['inventory.view']])->assertCreated();
        $role = Role::where('name', 'Audit Me')->firstOrFail();
        $this->putJson("/api/roles/{$role->id}", ['description' => 'new'])->assertOk();
        $this->postJson("/api/roles/{$role->id}/permissions", ['permissions' => ['inventory.view', 'inventory.edit']])->assertOk();

        foreach (['role.created', 'role.updated', 'role.permissions_updated'] as $action) {
            $log = $this->assertAudited($action, $this->users['admin']);
            $this->assertSame('security', $log->category, $action);
            $this->assertSame('warning', $log->severity, $action);
        }
    }

    // ------------------------------------------------------------------ MEDIUM: super_admin across organizations

    public function test_super_admin_can_manage_a_user_in_another_organization(): void
    {
        $foreignUser = $this->makeRoleUser('employee', $this->otherOrg, $this->otherTeam);
        $superAdmin = $this->users['super_admin'];

        $this->assertTrue($superAdmin->canManageUser($foreignUser));
        $this->assertFalse($this->users['organization_owner']->canManageUser($foreignUser));
        $this->assertFalse($this->users['admin']->canManageUser($foreignUser));

        // web
        $this->actingAs($superAdmin)->get(route('users.edit', $foreignUser))->assertOk();
        $this->actingAs($superAdmin)->put(route('users.update', $foreignUser), ['name' => 'Renamed Web', 'email' => $foreignUser->email])->assertSessionHasNoErrors();
        $this->assertSame('Renamed Web', $foreignUser->fresh()->name);

        // api
        $this->api($superAdmin);
        $this->putJson("/api/users/{$foreignUser->id}", ['name' => 'Renamed Api', 'is_active' => false])->assertOk();
        $this->assertSame('Renamed Api', $foreignUser->fresh()->name);
        $this->assertFalse((bool) $foreignUser->fresh()->is_active);

        $this->deleteJson("/api/users/{$foreignUser->id}")->assertOk();
        $this->assertSoftDeleted('users', ['id' => $foreignUser->id]);
    }

    public function test_other_roles_still_cannot_reach_users_of_another_organization(): void
    {
        $foreignUser = $this->makeRoleUser('employee', $this->otherOrg, $this->otherTeam);

        foreach (['organization_owner', 'admin'] as $slug) {
            $this->api($this->users[$slug]);
            $this->putJson("/api/users/{$foreignUser->id}", ['name' => 'Hacked'])->assertNotFound();
            $this->deleteJson("/api/users/{$foreignUser->id}")->assertNotFound();
        }
        $this->assertNotSame('Hacked', $foreignUser->fresh()->name);
    }

    // ------------------------------------------------------------------ LOW: mobile self-edit

    public function test_employee_can_edit_own_name_and_email_but_nothing_else(): void
    {
        $employee = $this->users['employee'];
        $this->api($employee);

        $this->putJson("/api/users/{$employee->id}", ['name' => 'New Name', 'email' => 'new.name@example.test'])->assertOk();
        $employee->refresh();
        $this->assertSame('New Name', $employee->name);
        $this->assertSame('new.name@example.test', $employee->email);

        $adminRoleId = Role::where('slug', 'admin')->whereNull('organization_id')->value('id');
        $this->putJson("/api/users/{$employee->id}", ['role_id' => $adminRoleId])->assertForbidden();
        $this->putJson("/api/users/{$employee->id}", ['name' => 'Sneaky', 'is_active' => false])->assertForbidden();
        $this->assertSame('employee', $employee->fresh()->getPrimaryRole());
        $this->assertTrue((bool) $employee->fresh()->is_active);
        $this->assertSame('New Name', $employee->fresh()->name);
    }

    public function test_employee_still_cannot_edit_a_colleague(): void
    {
        $this->api($this->users['employee']);
        $this->putJson("/api/users/{$this->users['lister']->id}", ['name' => 'Nope'])->assertForbidden();
        $this->assertNotSame('Nope', $this->users['lister']->fresh()->name);
    }

    // ------------------------------------------------------------------ LOW: legacy custom roles

    public function test_org_custom_role_restricted_permissions_are_ignored(): void
    {
        $role = $this->customRole(['*', 'admin.access', 'roles.edit_system', 'roles.edit', 'inventory.view']);
        $user = $this->userWithRole($role);

        $effective = $user->getEffectivePermissions();
        $this->assertContains('roles.edit', $effective);
        $this->assertContains('inventory.view', $effective);
        foreach (User::RESTRICTED_PERMISSIONS as $restricted) {
            $this->assertNotContains($restricted, $effective);
        }
        $this->assertFalse($user->canGrantPermission('admin.access'));
    }

    public function test_system_roles_keep_their_restricted_permissions(): void
    {
        $this->assertContains('admin.access', $this->users['admin']->getEffectivePermissions());
        $this->assertContains('admin.access', $this->users['super_admin']->getEffectivePermissions());
    }

    public function test_org_custom_role_level_is_capped_below_the_owner(): void
    {
        $role = $this->customRole(['inventory.view'], ['level' => 99999]);
        $user = $this->userWithRole($role);
        $ownerLevel = $this->users['organization_owner']->highestRoleLevel();

        $this->assertSame($ownerLevel - 1, $user->highestRoleLevel());
        $this->assertFalse($user->canManageUser($this->users['organization_owner']));
        $this->assertTrue($this->users['organization_owner']->canManageUser($user));
        $this->assertFalse($user->canGrantRole(Role::where('slug', 'organization_owner')->whereNull('organization_id')->firstOrFail()));
    }
}
