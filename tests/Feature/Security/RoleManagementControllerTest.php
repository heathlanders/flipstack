<?php

namespace Tests\Feature\Security;

use App\Models\Organization\Organization;
use App\Models\Organization\Team;
use App\Models\User\Role;
use App\Models\User\User;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\AssertsAudits;
use Tests\Support\SeedsRoleUsers;
use Tests\TestCase;

/**
 * RoleManagementController manages role DEFINITIONS (who may create/edit/delete a role and its permissions).
 * Assigning a role to a person is covered by RoleAssignmentTest. Real seeded roles, real gates.
 */
class RoleManagementControllerTest extends TestCase
{
    use AssertsAudits;
    use RefreshDatabase;
    use SeedsRoleUsers;

    private Organization $org;

    private Team $team;

    private Organization $otherOrg;

    /** @var array<string, User> */
    private array $users;

    private Role $ownRole;

    private Role $foreignRole;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(ValidateCsrfToken::class);
        $this->seedSystemRoles();
        [$this->org, $this->team] = $this->makeOrgWithTeam();
        [$this->otherOrg] = $this->makeOrgWithTeam();
        $this->users = $this->makeUsersForEveryRole($this->org, $this->team);

        $this->ownRole = Role::create(['name' => 'Own Custom', 'slug' => 'own-custom', 'organization_id' => $this->org->id, 'permissions' => ['inventory.view'], 'is_active' => true, 'is_default' => false, 'is_system' => false]);
        $this->foreignRole = Role::create(['name' => 'Foreign Custom', 'slug' => 'foreign-custom', 'organization_id' => $this->otherOrg->id, 'permissions' => ['inventory.view'], 'is_active' => true, 'is_default' => false, 'is_system' => false]);
    }

    private function systemRole(string $slug = 'employee'): Role
    {
        return Role::where('slug', $slug)->whereNull('organization_id')->firstOrFail();
    }

    private function payload(array $extra = []): array
    {
        return array_merge(['name' => 'Floor Lead', 'description' => 'x', 'permissions' => ['inventory.view']], $extra);
    }

    // ------------------------------------------------------------------ who can manage roles at all

    public function test_only_owner_admin_and_super_admin_can_open_or_create_roles(): void
    {
        $allowed = ['super_admin', 'organization_owner', 'admin'];

        foreach ($this->users as $slug => $user) {
            $index = $this->actingAs($user)->get(route('roles.index'));
            $create = $this->actingAs($user)->get(route('roles.create'));
            $store = $this->actingAs($user)->post(route('roles.store'), $this->payload(['name' => "Role by {$slug}"]));

            if (in_array($slug, $allowed, true)) {
                $index->assertOk();
                $create->assertOk();
                $store->assertSessionHasNoErrors();
                $this->assertDatabaseHas('roles', ['name' => "Role by {$slug}", 'organization_id' => $this->org->id]);
            } else {
                $index->assertForbidden();
                $create->assertForbidden();
                $store->assertForbidden();
                $this->assertDatabaseMissing('roles', ['name' => "Role by {$slug}"]);
            }
        }
    }

    public function test_store_creates_an_org_scoped_non_system_role_and_audits(): void
    {
        $owner = $this->users['organization_owner'];

        $this->actingAs($owner)->post(route('roles.store'), $this->payload())->assertRedirect(route('roles.index'));

        $role = Role::where('name', 'Floor Lead')->firstOrFail();
        $this->assertSame($this->org->id, $role->organization_id);
        $this->assertFalse((bool) $role->is_system);
        $this->assertFalse((bool) $role->is_default);
        $this->assertSame(['inventory.view'], $role->permissions);
        $this->assertAudited('role_created', $owner, ['role_id' => $role->id]);
    }

    public function test_store_rejects_unknown_permissions(): void
    {
        $this->actingAs($this->users['organization_owner'])
            ->post(route('roles.store'), $this->payload(['permissions' => ['inventory.view', '*']]))
            ->assertSessionHasErrors('permissions.1');
        $this->assertDatabaseMissing('roles', ['name' => 'Floor Lead']);
    }

    public function test_a_custom_role_cannot_take_the_name_of_a_system_role(): void
    {
        // A custom role named "Admin" would get slug "admin", and hasPermission() treats slug "admin" as allow-everything
        foreach (['Admin', 'Organization Owner', 'Super Admin', 'organization_owner'] as $name) {
            $this->actingAs($this->users['organization_owner'])
                ->post(route('roles.store'), $this->payload(['name' => $name]))
                ->assertSessionHasErrors('name');
        }
        $this->assertSame(0, Role::where('organization_id', $this->org->id)->whereIn('slug', ['admin', 'organization-owner', 'super-admin', 'organization_owner'])->count());

        $this->actingAs($this->users['organization_owner'])
            ->put(route('roles.update', $this->ownRole), $this->payload(['name' => 'Admin']))
            ->assertSessionHasErrors('name');
        $this->assertSame('own-custom', $this->ownRole->fresh()->slug);
    }

    // ------------------------------------------------------------------ update

    public function test_owner_and_admin_can_update_their_own_orgs_custom_role_and_it_is_audited(): void
    {
        foreach (['organization_owner', 'admin'] as $slug) {
            $actor = $this->users[$slug];
            $this->actingAs($actor)
                ->put(route('roles.update', $this->ownRole), $this->payload(['name' => "Renamed by {$slug}", 'permissions' => ['inventory.view', 'products.view']]))
                ->assertSessionHasNoErrors();

            $this->assertSame("Renamed by {$slug}", $this->ownRole->fresh()->name);
            $this->assertAudited('role_updated', $actor, ['role_id' => $this->ownRole->id, 'new_permissions_count' => 2]);
        }
    }

    public function test_roles_without_role_edit_rights_cannot_update_even_their_own_orgs_role(): void
    {
        foreach (['manager', 'buyer', 'employee'] as $slug) {
            $this->actingAs($this->users[$slug])
                ->put(route('roles.update', $this->ownRole), $this->payload(['name' => 'Hacked']))
                ->assertForbidden();
        }
        $this->assertSame('Own Custom', $this->ownRole->fresh()->name);
    }

    public function test_owner_and_admin_cannot_edit_another_orgs_role(): void
    {
        foreach (['organization_owner', 'admin'] as $slug) {
            $this->actingAs($this->users[$slug])->put(route('roles.update', $this->foreignRole), $this->payload(['name' => 'Hacked']))->assertForbidden();
            $this->actingAs($this->users[$slug])->get(route('roles.edit', $this->foreignRole))->assertForbidden();
            $this->actingAs($this->users[$slug])->get(route('roles.show', $this->foreignRole))->assertForbidden();
        }
        $this->assertSame('Foreign Custom', $this->foreignRole->fresh()->name);
        $this->assertNotAudited('role_updated');
    }

    public function test_owner_and_admin_cannot_rewrite_shared_system_roles(): void
    {
        // System roles are shared by every tenant: editing one would change every organization's permissions
        $before = $this->systemRole('employee')->permissions;

        foreach (['organization_owner', 'admin'] as $slug) {
            $this->actingAs($this->users[$slug])
                ->put(route('roles.update', $this->systemRole('employee')), $this->payload(['name' => 'Employee', 'permissions' => ['admin.access']]))
                ->assertForbidden();
            $this->actingAs($this->users[$slug])
                ->post(route('roles.update-permissions', $this->systemRole('employee')), ['permissions' => ['admin.access']])
                ->assertForbidden();
        }

        $this->assertSame($before, $this->systemRole('employee')->permissions);
    }

    // ------------------------------------------------------------------ permissions

    public function test_updating_permissions_resolves_dependencies_and_audits(): void
    {
        $owner = $this->users['organization_owner'];

        $this->actingAs($owner)
            ->post(route('roles.update-permissions', $this->ownRole), ['permissions' => ['products.edit']])
            ->assertSessionHasNoErrors();

        $this->assertEqualsCanonicalizing(['products.edit', 'products.view'], $this->ownRole->fresh()->permissions);
        $this->assertAudited('role_permissions_updated', $owner, ['role_id' => $this->ownRole->id]);
    }

    public function test_permissions_of_another_orgs_role_cannot_be_read_or_changed(): void
    {
        foreach (['organization_owner', 'admin'] as $slug) {
            $this->actingAs($this->users[$slug])->get(route('roles.permissions', $this->foreignRole))->assertForbidden();
            $this->actingAs($this->users[$slug])
                ->post(route('roles.update-permissions', $this->foreignRole), ['permissions' => ['admin.access']])
                ->assertForbidden();
        }
        $this->assertSame(['inventory.view'], $this->foreignRole->fresh()->permissions);
    }

    public function test_non_admin_roles_cannot_change_permissions(): void
    {
        foreach (['manager', 'lister', 'employee'] as $slug) {
            $this->actingAs($this->users[$slug])
                ->post(route('roles.update-permissions', $this->ownRole), ['permissions' => ['admin.access']])
                ->assertForbidden();
        }
        $this->assertSame(['inventory.view'], $this->ownRole->fresh()->permissions);
    }

    // ------------------------------------------------------------------ delete

    public function test_owner_can_delete_an_unused_custom_role_and_it_is_audited(): void
    {
        $owner = $this->users['organization_owner'];

        $this->actingAs($owner)->delete(route('roles.destroy', $this->ownRole))->assertRedirect(route('roles.index'));

        $this->assertSoftDeleted('roles', ['id' => $this->ownRole->id]);
        $this->assertAudited('role_deleted', $owner, ['role_id' => $this->ownRole->id]);
    }

    public function test_a_role_in_use_cannot_be_deleted(): void
    {
        $this->users['employee']->roles()->attach($this->ownRole->id, ['organization_id' => $this->org->id, 'team_id' => null]);

        $this->actingAs($this->users['organization_owner'])->delete(route('roles.destroy', $this->ownRole))->assertSessionHasErrors('error');

        $this->assertNotSoftDeleted('roles', ['id' => $this->ownRole->id]);
        $this->assertNotAudited('role_deleted');
    }

    public function test_owner_and_admin_cannot_delete_another_orgs_or_system_roles(): void
    {
        foreach (['organization_owner', 'admin'] as $slug) {
            $this->actingAs($this->users[$slug])->delete(route('roles.destroy', $this->foreignRole))->assertForbidden();
            $this->actingAs($this->users[$slug])->delete(route('roles.destroy', $this->systemRole('shipper')))->assertForbidden();
        }
        $this->assertNotSoftDeleted('roles', ['id' => $this->foreignRole->id]);
        $this->assertNotSoftDeleted('roles', ['id' => $this->systemRole('shipper')->id]);
        $this->assertNotAudited('role_deleted');
    }

    public function test_roles_without_delete_rights_cannot_delete(): void
    {
        foreach (['manager', 'buyer', 'employee'] as $slug) {
            $this->actingAs($this->users[$slug])->delete(route('roles.destroy', $this->ownRole))->assertForbidden();
        }
        $this->assertNotSoftDeleted('roles', ['id' => $this->ownRole->id]);
    }

    // ------------------------------------------------------------------ read isolation

    public function test_index_lists_system_roles_and_own_custom_roles_but_not_other_orgs_roles(): void
    {
        $this->actingAs($this->users['organization_owner'])->get(route('roles.index', ['per_page' => 100]))
            ->assertOk()
            ->assertInertia(function ($page) {
                $slugs = collect($page->toArray()['props']['roles']['data'])->pluck('slug');
                $this->assertTrue($slugs->contains('own-custom'));
                $this->assertTrue($slugs->contains('employee'));
                $this->assertFalse($slugs->contains('foreign-custom'), 'another organization\'s custom role leaked into the list');
            });
    }

    public function test_owner_can_view_own_and_system_roles(): void
    {
        $this->actingAs($this->users['organization_owner'])->get(route('roles.show', $this->ownRole))->assertOk();
        $this->actingAs($this->users['organization_owner'])->get(route('roles.show', $this->systemRole('buyer')))->assertOk();
    }

    // ------------------------------------------------------------------ permission ceiling, can_edit

    private function roleManager(array $permissions = ['roles.view', 'roles.create', 'roles.edit', 'roles.manage_permissions', 'inventory.view']): User
    {
        $role = Role::create(['name' => 'Role Manager', 'slug' => 'role-manager', 'organization_id' => $this->org->id, 'permissions' => $permissions, 'level' => 300, 'is_active' => true, 'is_default' => false, 'is_system' => false]);
        $user = User::factory()->create(['organization_id' => $this->org->id, 'current_team_id' => $this->team->id, 'is_active' => true]);
        $user->roles()->attach($role->id, ['organization_id' => $this->org->id, 'team_id' => null]);
        $this->team->users()->attach($user->id, ['role' => 'member']);
        \App\Models\System\OnboardingProgress::create([
            'user_id' => $user->id, 'organization_id' => $this->org->id, 'started_at' => now()->subHour(),
            'completed_at' => now(), 'current_step' => 'completed', 'steps_completed' => ['welcome'],
        ]);

        return $user;
    }

    public function test_a_role_cannot_be_created_with_permissions_the_creator_lacks(): void
    {
        $manager = $this->roleManager();

        $this->actingAs($manager)->post(route('roles.store'), $this->payload(['permissions' => ['inventory.view', 'billing.manage']]))
            ->assertSessionHasErrors('permissions');
        $this->assertDatabaseMissing('roles', ['name' => 'Floor Lead']);

        $this->actingAs($manager)->post(route('roles.store'), $this->payload(['permissions' => ['inventory.view']]))
            ->assertSessionHasNoErrors();
        $this->assertDatabaseHas('roles', ['name' => 'Floor Lead']);
    }

    public function test_role_permissions_cannot_be_raised_above_the_editors_own(): void
    {
        $manager = $this->roleManager();

        $this->actingAs($manager)->put(route('roles.update', $this->ownRole), $this->payload(['name' => 'Own Custom', 'permissions' => ['inventory.view', 'users.delete']]))
            ->assertSessionHasErrors('permissions');
        $this->assertSame(['inventory.view'], $this->ownRole->fresh()->permissions);

        $this->actingAs($manager)->put(route('roles.update-permissions', $this->ownRole), ['permissions' => ['inventory.view', 'users.delete']])
            ->assertSessionHasErrors('permissions');
        $this->assertSame(['inventory.view'], $this->ownRole->fresh()->permissions);
    }

    public function test_admin_cannot_hand_a_role_roles_edit_system_or_wildcard(): void
    {
        foreach (['roles.edit_system', '*'] as $perm) {
            $this->actingAs($this->users['admin'])->post(route('roles.store'), $this->payload(['permissions' => [$perm]]))
                ->assertSessionHasErrors('permissions.0');
        }
        $this->assertDatabaseMissing('roles', ['name' => 'Floor Lead']);
    }

    public function test_can_edit_in_the_index_matches_the_edit_role_gate(): void
    {
        foreach (['organization_owner', 'admin'] as $slug) {
            $actor = $this->users[$slug];
            $this->actingAs($actor)->get(route('roles.index', ['per_page' => 100]))
                ->assertOk()
                ->assertInertia(function ($page) use ($actor, $slug) {
                    $rows = $page->toArray()['props']['roles']['data'];
                    $this->assertNotEmpty($rows);
                    foreach ($rows as $row) {
                        $this->assertSame(
                            \Illuminate\Support\Facades\Gate::forUser($actor)->allows('edit-role', Role::find($row['id'])),
                            $row['can_edit'],
                            "[$slug] can_edit for role [{$row['slug']}] must follow the edit-role gate"
                        );
                    }
                });
        }
    }
}
