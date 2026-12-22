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
 * Assigning / removing a user's role, on the web (UserManagementController::update) and on the
 * mobile API (Api\UserController). Real seeded roles, real gates and policies (no Gate::before stub).
 */
class RoleAssignmentTest extends TestCase
{
    use AssertsAudits;
    use RefreshDatabase;
    use SeedsRoleUsers;

    private const NEW_PASSWORD = 'Str0ng!Passw0rd#2026';

    private Organization $org;

    private Team $team;

    private Organization $otherOrg;

    /** @var array<string, User> */
    private array $users;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(ValidateCsrfToken::class);
        $this->seedSystemRoles();
        [$this->org, $this->team] = $this->makeOrgWithTeam();
        [$this->otherOrg] = $this->makeOrgWithTeam();
        $this->users = $this->makeUsersForEveryRole($this->org, $this->team);
    }

    private function roleId(string $slug): int
    {
        return Role::where('slug', $slug)->whereNull('organization_id')->value('id');
    }

    private function slugOf(User $user): ?string
    {
        return $user->fresh()->getPrimaryRole();
    }

    /** PUT users.update keeping the profile unchanged, optionally changing the role. */
    private function putRole(User $actor, User $target, ?int $roleId, array $extra = [])
    {
        $payload = array_merge(['name' => $target->name, 'email' => $target->email], $extra);
        if ($roleId !== null) {
            $payload['role_id'] = $roleId;
        }

        return $this->actingAs($actor)->put(route('users.update', $target), $payload);
    }

    // ------------------------------------------------------------------ who may assign

    public function test_only_roles_with_user_edit_and_role_assign_rights_can_assign_roles(): void
    {
        // manager: AMBIGUOUS - treated as part of the manager gate elsewhere, but the seed gives it neither
        // users.edit nor roles.assign_users, so it cannot assign roles today.
        $allowed = ['super_admin', 'organization_owner', 'admin'];

        foreach ($this->users as $slug => $actor) {
            if ($slug === 'employee') {
                continue;
            }
            $target = $this->makeRoleUser('employee', $this->org, $this->team);
            $response = $this->putRole($actor, $target, $this->roleId('buyer'));

            if (in_array($slug, $allowed, true)) {
                $response->assertSessionHasNoErrors();
                $this->assertSame('buyer', $this->slugOf($target), "[$slug] should be able to assign");
            } else {
                $response->assertForbidden();
                $this->assertSame('employee', $this->slugOf($target), "[$slug] must not change the role");
            }
        }
    }

    public function test_role_assignment_is_audited_with_actor_and_before_after(): void
    {
        $owner = $this->users['organization_owner'];
        $target = $this->users['employee'];

        $this->putRole($owner, $target, $this->roleId('buyer'))->assertSessionHasNoErrors();

        $row = $this->assertAudited('user.role.assigned', $owner, ['previous_role' => 'employee', 'role' => 'buyer']);
        $this->assertSame('warning', $row->severity);
        $this->assertSame($this->org->id, $row->organization_id);
    }

    public function test_keeping_the_same_role_is_not_audited_as_a_change(): void
    {
        $this->putRole($this->users['organization_owner'], $this->users['buyer'], $this->roleId('buyer'))->assertSessionHasNoErrors();
        $this->assertNotAudited('user.role.assigned');
    }

    // ------------------------------------------------------------------ escalation

    public function test_a_user_cannot_promote_themselves(): void
    {
        foreach (['employee', 'lister', 'manager', 'admin'] as $slug) {
            $actor = $this->users[$slug];
            foreach (['organization_owner', 'admin', 'super_admin'] as $target) {
                if ($target === $slug) {
                    continue; // asking for the role you already hold is not a promotion
                }
                $this->putRole($actor, $actor, $this->roleId($target))->assertSessionHasErrors('role_id');
                $this->assertSame($slug, $this->slugOf($actor), "[$slug] must stay [$slug] after asking for [$target]");
            }
        }
        $this->assertNotAudited('user.role.assigned');
    }

    public function test_a_user_can_still_edit_their_own_profile_without_touching_the_role(): void
    {
        $employee = $this->users['employee'];

        $this->putRole($employee, $employee, null, ['name' => 'Renamed Employee'])->assertSessionHasNoErrors();

        $this->assertSame('Renamed Employee', $employee->fresh()->name);
        $this->assertSame('employee', $this->slugOf($employee));
    }

    public function test_an_owner_cannot_change_their_own_role(): void
    {
        $owner = $this->users['organization_owner'];
        $this->putRole($owner, $owner, $this->roleId('manager'))->assertSessionHasErrors('role_id');
        $this->assertSame('organization_owner', $this->slugOf($owner));
    }

    public function test_admin_cannot_assign_owner_or_super_admin(): void
    {
        $target = $this->users['employee'];
        foreach (['organization_owner', 'super_admin'] as $slug) {
            $this->putRole($this->users['admin'], $target, $this->roleId($slug))->assertSessionHasErrors('role_id');
            $this->assertSame('employee', $this->slugOf($target));
        }
        $this->putRole($this->users['admin'], $target, $this->roleId('admin'))->assertSessionHasNoErrors();
        $this->assertSame('admin', $this->slugOf($target));
    }

    public function test_nobody_but_a_super_admin_can_assign_super_admin(): void
    {
        $target = $this->users['employee'];
        $this->putRole($this->users['organization_owner'], $target, $this->roleId('super_admin'))->assertSessionHasErrors('role_id');
        $this->assertSame('employee', $this->slugOf($target));

        $this->putRole($this->users['super_admin'], $target, $this->roleId('super_admin'))->assertSessionHasNoErrors();
        $this->assertSame('super_admin', $this->slugOf($target));
    }

    public function test_admin_cannot_demote_an_owner_but_an_owner_can_demote_an_admin(): void
    {
        $this->putRole($this->users['admin'], $this->users['organization_owner'], $this->roleId('employee'))->assertSessionHasErrors('role_id');
        $this->assertSame('organization_owner', $this->slugOf($this->users['organization_owner']));

        $this->putRole($this->users['organization_owner'], $this->users['admin'], $this->roleId('manager'))->assertSessionHasNoErrors();
        $this->assertSame('manager', $this->slugOf($this->users['admin']));
    }

    // ------------------------------------------------------------------ last owner

    public function test_the_last_organization_owner_cannot_be_demoted(): void
    {
        $owner = $this->users['organization_owner'];

        // super_admin outranks the owner, so level alone would allow it; the last-owner guard must stop it
        $this->putRole($this->users['super_admin'], $owner, $this->roleId('admin'))->assertSessionHasErrors('role_id');
        $this->assertSame('organization_owner', $this->slugOf($owner));
    }

    public function test_an_owner_can_be_demoted_when_another_owner_remains(): void
    {
        $second = $this->makeRoleUser('organization_owner', $this->org, $this->team);

        $this->putRole($this->users['organization_owner'], $second, $this->roleId('admin'))->assertSessionHasNoErrors();

        $this->assertSame('admin', $this->slugOf($second));
        $this->assertSame('organization_owner', $this->slugOf($this->users['organization_owner']));
    }

    // ------------------------------------------------------------------ tenancy

    public function test_a_role_of_another_organization_cannot_be_assigned(): void
    {
        $foreignRole = Role::factory()->create(['organization_id' => $this->otherOrg->id, 'slug' => 'foreign_custom', 'level' => 10, 'is_active' => true]);
        $ownRole = Role::factory()->create(['organization_id' => $this->org->id, 'slug' => 'own_custom', 'level' => 10, 'is_active' => true]);
        $target = $this->users['employee'];

        $this->putRole($this->users['organization_owner'], $target, $foreignRole->id)->assertSessionHasErrors('role_id');
        $this->assertSame('employee', $this->slugOf($target));

        $this->putRole($this->users['organization_owner'], $target, $ownRole->id)->assertSessionHasNoErrors();
        $this->assertSame('own_custom', $this->slugOf($target));
    }

    public function test_an_owner_of_another_org_cannot_edit_or_re_role_our_users(): void
    {
        $foreignOwner = $this->makeRoleUser('organization_owner', $this->otherOrg);
        $foreignAdmin = $this->makeRoleUser('admin', $this->otherOrg);
        $target = $this->users['employee'];

        foreach ([$foreignOwner, $foreignAdmin] as $actor) {
            $this->putRole($actor, $target, $this->roleId('buyer'), ['name' => 'Hijacked'])->assertStatus(403);
            $this->actingAs($actor)->get(route('users.edit', $target))->assertStatus(403);
        }

        $fresh = $target->fresh();
        $this->assertNotSame('Hijacked', $fresh->name);
        $this->assertSame('employee', $this->slugOf($target));
        $this->assertNotAudited('user.role.assigned');
    }

    // ------------------------------------------------------------------ mobile API

    public function test_api_user_update_applies_the_same_role_rules(): void
    {
        $target = $this->users['employee'];

        // privilege escalation: admin -> owner, self-promotion, foreign role
        Sanctum::actingAs($this->users['admin']);
        $this->putJson("/api/users/{$target->id}", ['role_id' => $this->roleId('organization_owner')])->assertForbidden();
        $this->putJson("/api/users/{$this->users['admin']->id}", ['role_id' => $this->roleId('organization_owner')])->assertForbidden();
        $this->assertSame('employee', $this->slugOf($target));
        $this->assertSame('admin', $this->slugOf($this->users['admin']));
        $this->assertNotAudited('user.role.assigned');

        // legitimate change is applied and audited
        $this->putJson("/api/users/{$target->id}", ['role_id' => $this->roleId('buyer')])->assertOk();
        $this->assertSame('buyer', $this->slugOf($target));
        $this->assertAudited('user.role.assigned', $this->users['admin'], ['role' => 'buyer', 'source' => 'mobile']);
    }

    public function test_api_user_update_cannot_cross_organizations(): void
    {
        Sanctum::actingAs($this->makeRoleUser('organization_owner', $this->otherOrg));

        $target = $this->users['employee'];
        $this->putJson("/api/users/{$target->id}", ['role_id' => $this->roleId('buyer')])->assertNotFound();
        $this->assertSame('employee', $this->slugOf($target));
    }

    public function test_api_user_create_cannot_hand_out_a_role_above_the_creators(): void
    {
        Sanctum::actingAs($this->users['admin']);

        foreach (['organization_owner', 'super_admin'] as $slug) {
            $this->postJson('/api/users', [
                'name' => 'Sneaky', 'email' => "{$slug}@example.test", 'password' => 'password123', 'role_id' => $this->roleId($slug),
            ])->assertForbidden();
            $this->assertDatabaseMissing('users', ['email' => "{$slug}@example.test"]);
        }

        $this->postJson('/api/users', [
            'name' => 'Legit', 'email' => 'legit@example.test', 'password' => 'password123', 'role_id' => $this->roleId('lister'),
        ])->assertCreated();
        $this->assertAudited('user.role.assigned', $this->users['admin'], ['source' => 'mobile']);
    }

    // ================================================================== permissions, outranking, last owner

    private function customRole(string $slug, array $permissions, int $level = 500, ?Organization $org = null, string $scope = 'organization'): Role
    {
        return Role::create([
            'name' => ucfirst($slug), 'slug' => $slug, 'organization_id' => ($org ?? $this->org)->id,
            'permissions' => $permissions, 'level' => $level, 'is_active' => true, 'is_default' => false, 'is_system' => false, 'scope' => $scope,
        ]);
    }

    private function customActor(array $permissions, int $level = 500): User
    {
        $role = $this->customRole('lead-'.uniqid(), $permissions, $level);
        $user = User::factory()->create(['organization_id' => $this->org->id, 'current_team_id' => $this->team->id, 'is_active' => true]);
        $user->roles()->attach($role->id, ['organization_id' => $this->org->id, 'team_id' => null]);
        $this->team->users()->attach($user->id, ['role' => 'member']);
        \App\Models\System\OnboardingProgress::create([
            'user_id' => $user->id, 'organization_id' => $this->org->id, 'started_at' => now()->subHour(),
            'completed_at' => now(), 'current_step' => 'completed', 'steps_completed' => ['welcome'],
        ]);

        return $user;
    }

    // ---- 1. direct permissions

    public function test_a_user_cannot_grant_themselves_direct_permissions(): void
    {
        $employee = $this->users['employee'];

        foreach (['*', 'admin.access', 'roles.edit_system', 'users.edit'] as $perm) {
            $this->putRole($employee, $employee, null, ['permissions' => [$perm]])->assertSessionHasErrors('permissions');
            $this->assertEmpty($employee->fresh()->permissions ?? [], "[$perm] must not be stored");
        }
        $this->assertFalse($employee->fresh()->hasPermission('roles.edit_system'));
        $this->assertNotAudited('user.permissions.changed');
    }

    public function test_an_admin_cannot_change_their_own_permissions_either(): void
    {
        $admin = $this->users['admin'];
        $this->putRole($admin, $admin, null, ['permissions' => ['orders.view']])->assertSessionHasErrors('permissions');
        $this->assertEmpty($admin->fresh()->permissions ?? []);
    }

    public function test_editing_a_profile_without_a_permissions_field_keeps_stored_permissions(): void
    {
        $target = $this->users['employee'];
        $target->forceFill(['permissions' => ['orders.view']])->save();

        $this->putRole($this->users['admin'], $target, null, ['name' => 'Renamed'])->assertSessionHasNoErrors();

        $this->assertSame(['orders.view'], $target->fresh()->permissions);
    }

    public function test_permissions_of_another_user_are_restricted_to_known_keys_the_editor_holds(): void
    {
        $target = $this->users['employee'];
        $admin = $this->users['admin'];

        foreach ([['*'], ['admin.access'], ['roles.edit_system'], ['not.a.permission']] as $bad) {
            $this->putRole($admin, $target, null, ['permissions' => $bad])->assertSessionHasErrors('permissions');
            $this->assertEmpty($target->fresh()->permissions ?? [], json_encode($bad).' must not be stored');
        }

        $this->putRole($admin, $target, null, ['permissions' => ['orders.view']])->assertSessionHasNoErrors();
        $this->assertSame(['orders.view'], $target->fresh()->permissions);
        $row = $this->assertAudited('user.permissions.changed', $admin, ['added' => ['orders.view']]);
        $this->assertSame('security', $row->category);
    }

    public function test_changing_permissions_needs_roles_assign_users_and_permissions_the_editor_holds(): void
    {
        $target = $this->users['employee'];

        // users.edit but no roles.assign_users
        $editorOnly = $this->customActor(['users.edit', 'users.view']);
        $this->putRole($editorOnly, $target, null, ['permissions' => ['users.view']])->assertSessionHasErrors('permissions');
        $this->assertEmpty($target->fresh()->permissions ?? []);

        // roles.assign_users, but does not itself hold orders.process
        $assigner = $this->customActor(['users.edit', 'roles.assign_users', 'orders.view']);
        $this->putRole($assigner, $target, null, ['permissions' => ['orders.process']])->assertSessionHasErrors('permissions');
        $this->assertEmpty($target->fresh()->permissions ?? []);

        $this->putRole($assigner, $target, null, ['permissions' => ['orders.view']])->assertSessionHasNoErrors();
        $this->assertSame(['orders.view'], $target->fresh()->permissions);
    }

    public function test_permissions_of_a_user_who_outranks_the_editor_cannot_be_changed(): void
    {
        $owner = $this->users['organization_owner'];
        $this->putRole($this->users['admin'], $owner, null, ['permissions' => ['orders.view']])->assertForbidden();
        $this->assertEmpty($owner->fresh()->permissions ?? []);
    }

    // ---- 2. mobile API enforces inside the controller (middleware is soft)

    public function test_api_user_create_requires_users_create_even_when_middleware_is_soft(): void
    {
        $this->assertFalse((bool) config('mobile.authz_enforce'));
        Sanctum::actingAs($this->users['employee']);

        $this->postJson('/api/users', ['name' => 'X', 'email' => 'x@example.test', 'password' => 'password123'])->assertForbidden();
        $this->assertDatabaseMissing('users', ['email' => 'x@example.test']);

        Sanctum::actingAs($this->users['admin']);
        $this->postJson('/api/users', ['name' => 'X', 'email' => 'x@example.test', 'password' => 'password123'])->assertCreated();
    }

    public function test_api_user_update_requires_users_edit_and_spares_users_who_outrank_the_caller(): void
    {
        $owner = $this->users['organization_owner'];

        Sanctum::actingAs($this->users['employee']);
        $this->putJson("/api/users/{$this->users['buyer']->id}", ['name' => 'Hacked'])->assertForbidden();
        $this->assertNotSame('Hacked', $this->users['buyer']->fresh()->name);

        Sanctum::actingAs($this->users['admin']);
        $this->putJson("/api/users/{$owner->id}", ['email' => 'owned@example.test'])->assertForbidden();
        $this->putJson("/api/users/{$owner->id}", ['is_active' => false])->assertForbidden();
        $this->assertNotSame('owned@example.test', $owner->fresh()->email);
        $this->assertTrue((bool) $owner->fresh()->is_active);

        $this->putJson("/api/users/{$this->users['buyer']->id}", ['name' => 'Fine'])->assertOk();
    }

    public function test_api_user_update_cannot_cross_organizations_for_non_role_fields(): void
    {
        Sanctum::actingAs($this->makeRoleUser('organization_owner', $this->otherOrg));
        $this->putJson("/api/users/{$this->users['employee']->id}", ['email' => 'x@example.test'])->assertNotFound();
        $this->assertNotSame('x@example.test', $this->users['employee']->fresh()->email);
    }

    public function test_api_destroy_requires_permission_and_spares_users_who_outrank_the_caller(): void
    {
        Sanctum::actingAs($this->users['employee']);
        $this->deleteJson("/api/users/{$this->users['buyer']->id}")->assertForbidden();
        $this->assertNotSoftDeleted('users', ['id' => $this->users['buyer']->id]);

        Sanctum::actingAs($this->users['admin']);
        $this->deleteJson("/api/users/{$this->users['organization_owner']->id}")->assertForbidden();
        $this->assertNotSoftDeleted('users', ['id' => $this->users['organization_owner']->id]);
    }

    // ---- 3. outranking applies to every user action

    public function test_admin_cannot_edit_email_or_deactivate_the_owner_on_the_web(): void
    {
        $owner = $this->users['organization_owner'];
        $admin = $this->users['admin'];

        $this->putRole($admin, $owner, null, ['email' => 'takeover@example.test'])->assertForbidden();
        $this->putRole($admin, $owner, null, ['is_active' => false])->assertForbidden();

        $fresh = $owner->fresh();
        $this->assertNotSame('takeover@example.test', $fresh->email);
        $this->assertTrue((bool) $fresh->is_active);
    }

    public function test_admin_cannot_reset_the_password_of_the_owner(): void
    {
        $owner = $this->users['organization_owner'];
        $this->assertTrue(\Illuminate\Support\Facades\Gate::forUser($this->users['admin'])->denies('resetUserPassword', $owner));
        $this->assertTrue(\Illuminate\Support\Facades\Gate::forUser($this->users['organization_owner'])->allows('resetUserPassword', $this->users['admin']));

        $old = $owner->password;
        $this->actingAs($this->users['admin']);
        $request = \Illuminate\Http\Request::create('/x', 'POST', ['password' => self::NEW_PASSWORD, 'password_confirmation' => self::NEW_PASSWORD]);
        $request->setUserResolver(fn () => $this->users['admin']);
        try {
            app(\App\Http\Controllers\User\UserManagementController::class)->resetPassword($request, $owner);
            $this->fail('resetPassword on the owner must be refused');
        } catch (\Illuminate\Auth\Access\AuthorizationException) {
        }
        $this->assertSame($old, $owner->fresh()->password);
    }

    public function test_password_reset_of_another_user_is_a_security_audit_event(): void
    {
        $owner = $this->users['organization_owner'];
        $target = $this->users['admin'];
        $this->actingAs($owner);
        $request = \Illuminate\Http\Request::create('/x', 'POST', ['password' => self::NEW_PASSWORD, 'password_confirmation' => self::NEW_PASSWORD]);
        $request->setUserResolver(fn () => $owner);

        app(\App\Http\Controllers\User\UserManagementController::class)->resetPassword($request, $target);

        $row = $this->assertAudited('user.password.reset', $owner, ['target_user_id' => $target->id]);
        $this->assertSame('security', $row->category);
        $this->assertSame('warning', $row->severity);
    }

    public function test_admin_cannot_deactivate_the_owner_through_the_controller_or_gate(): void
    {
        $owner = $this->users['organization_owner'];
        $this->assertTrue(\Illuminate\Support\Facades\Gate::forUser($this->users['admin'])->denies('deactivateUser', $owner));

        $this->actingAs($this->users['admin']);
        $request = \Illuminate\Http\Request::create('/x', 'POST');
        $request->setUserResolver(fn () => $this->users['admin']);
        try {
            app(\App\Http\Controllers\User\UserManagementController::class)->deactivate($request, $owner);
            $this->fail('deactivate on the owner must be refused');
        } catch (\Illuminate\Auth\Access\AuthorizationException) {
        }
        $this->assertTrue((bool) $owner->fresh()->is_active);
    }

    public function test_admin_cannot_delete_the_owner_but_can_delete_a_lower_user(): void
    {
        $this->actingAs($this->users['admin'])->delete(route('users.destroy', $this->users['organization_owner']))->assertForbidden();
        $this->assertNotSoftDeleted('users', ['id' => $this->users['organization_owner']->id]);

        $this->actingAs($this->users['admin'])->delete(route('users.destroy', $this->users['employee']))->assertSessionHasNoErrors();
        $this->assertSoftDeleted('users', ['id' => $this->users['employee']->id]);
        $this->assertAudited('user.deleted', $this->users['admin'], ['target_user_id' => $this->users['employee']->id]);
    }

    public function test_bulk_actions_skip_users_who_outrank_the_actor(): void
    {
        $owner = $this->users['organization_owner'];
        $employee = $this->users['employee'];

        foreach (['deactivate', 'delete'] as $action) {
            $this->actingAs($this->users['admin'])->post(route('users.bulk-action'), ['action' => $action, 'user_ids' => [$owner->id, $employee->id]]);
            $this->assertNotSoftDeleted('users', ['id' => $owner->id]);
            $this->assertTrue((bool) $owner->fresh()->is_active, "bulk $action must skip the owner");
        }
        $this->assertSoftDeleted('users', ['id' => $employee->id]);
    }

    // ---- 4. last active owner

    public function test_inactive_and_deleted_owners_do_not_count_as_other_owners(): void
    {
        $owner = $this->users['organization_owner'];
        $inactive = $this->makeRoleUser('organization_owner', $this->org, $this->team, ['is_active' => false]);
        $deleted = $this->makeRoleUser('organization_owner', $this->org, $this->team);
        $deleted->delete();

        $this->assertFalse($owner->hasOtherOrganizationOwner());
        $this->putRole($this->users['super_admin'], $owner, $this->roleId('admin'))->assertSessionHasErrors('role_id');
        $this->assertSame('organization_owner', $this->slugOf($owner));

        $active = $this->makeRoleUser('organization_owner', $this->org, $this->team);
        $this->assertTrue($owner->hasOtherOrganizationOwner());
    }

    public function test_the_last_owner_cannot_be_deactivated_or_deleted_on_web_and_api(): void
    {
        $owner = $this->users['organization_owner'];
        $super = $this->users['super_admin'];

        $this->putRole($super, $owner, null, ['is_active' => false])->assertSessionHasErrors();
        $this->actingAs($super)->delete(route('users.destroy', $owner));
        $this->actingAs($super)->post(route('users.bulk-action'), ['action' => 'deactivate', 'user_ids' => [$owner->id]]);
        $this->actingAs($super)->post(route('users.bulk-action'), ['action' => 'delete', 'user_ids' => [$owner->id]]);
        Sanctum::actingAs($super);
        $this->deleteJson("/api/users/{$owner->id}")->assertStatus(422);
        $this->putJson("/api/users/{$owner->id}", ['is_active' => false])->assertStatus(422);
        $this->putJson("/api/users/{$owner->id}", ['role_id' => $this->roleId('admin')])->assertForbidden();

        $fresh = User::find($owner->id);
        $this->assertNotNull($fresh);
        $this->assertTrue((bool) $fresh->is_active);
        $this->assertSame('organization_owner', $this->slugOf($owner));
    }

    public function test_last_owner_guard_locks_the_owner_rows(): void
    {
        $queries = [];
        \Illuminate\Support\Facades\DB::listen(function ($q) use (&$queries) {
            $queries[] = strtolower($q->sql);
        });

        $this->putRole($this->users['super_admin'], $this->users['organization_owner'], null, ['is_active' => false]);

        $this->assertTrue(
            collect($queries)->contains(fn ($sql) => str_contains($sql, 'from "users"') && str_contains($sql, 'for update')),
            'the last-owner check must run SELECT ... FOR UPDATE on the owner rows'
        );
    }

    public function test_an_owner_may_be_deactivated_when_another_active_owner_remains(): void
    {
        $second = $this->makeRoleUser('organization_owner', $this->org, $this->team);
        $this->putRole($this->users['organization_owner'], $second, null, ['is_active' => false])->assertSessionHasNoErrors();
        $this->assertFalse((bool) $second->fresh()->is_active);
    }

    // ---- 6. custom roles squatting on a reserved slug

    public function test_a_custom_role_with_a_reserved_slug_gets_no_privileges(): void
    {
        foreach (['admin', 'organization_owner', 'super_admin', 'manager'] as $slug) {
            // legacy rows: (slug, scope) is unique, so pre-existing squatters carry a different scope
            $role = $this->customRole($slug, ['inventory.view'], 10, null, 'team');
            $squatter = User::factory()->create(['organization_id' => $this->org->id, 'current_team_id' => $this->team->id, 'is_active' => true]);
            $squatter->roles()->attach($role->id, ['organization_id' => $this->org->id, 'team_id' => null]);

            $this->assertFalse($squatter->hasPermission('users.delete'), "[$slug] custom role must not allow everything");
            $this->assertFalse($squatter->hasRole($slug), "[$slug] custom role must not count as the system role");
            $this->assertNotSame($slug, $squatter->getPrimaryRole());
            $this->assertTrue($squatter->hasPermission('inventory.view'));
            $this->assertFalse(\Illuminate\Support\Facades\Gate::forUser($squatter)->allows('users.delete'));
            $role->delete();
        }
    }

    public function test_a_custom_owner_slug_does_not_count_as_another_owner(): void
    {
        $role = $this->customRole('organization_owner', [], 10, null, 'team');
        $fake = User::factory()->create(['organization_id' => $this->org->id, 'is_active' => true]);
        $fake->roles()->attach($role->id, ['organization_id' => $this->org->id, 'team_id' => null]);

        $this->assertFalse($this->users['organization_owner']->hasOtherOrganizationOwner());
    }

    // ---- 5. canGrantRole subset rule

    public function test_a_role_with_permissions_the_granter_lacks_cannot_be_granted(): void
    {
        $assigner = $this->customActor(['users.edit', 'roles.assign_users', 'inventory.view'], 500);
        $heavy = $this->customRole('heavy', ['inventory.view', 'inventory.delete'], 100);
        $light = $this->customRole('light', ['inventory.view'], 100);
        $target = $this->users['employee'];

        $this->assertFalse($assigner->canGrantRole($heavy));
        $this->assertTrue($assigner->canGrantRole($light));
        $this->assertTrue($this->users['admin']->canGrantRole($heavy));

        $this->putRole($assigner, $target, $heavy->id)->assertSessionHasErrors('role_id');
        $this->assertSame('employee', $this->slugOf($target));
        $this->putRole($assigner, $target, $light->id)->assertSessionHasNoErrors();
        $this->assertSame('light', $this->slugOf($target));
    }

    // ---- medium: role swap scope

    public function test_a_role_swap_replaces_only_the_roles_of_the_targets_organization(): void
    {
        $target = $this->users['employee'];
        $foreign = $this->customRole('foreign-role', [], 10, $this->otherOrg);
        $target->roles()->attach($foreign->id, ['organization_id' => $this->otherOrg->id, 'team_id' => null]);
        $extra = $this->customRole('extra-role', [], 10);
        $target->roles()->attach($extra->id, ['organization_id' => $this->org->id, 'team_id' => null]);

        $this->putRole($this->users['organization_owner'], $target, $this->roleId('buyer'))->assertSessionHasNoErrors();

        $ownOrgRoles = $target->roles()->wherePivot('organization_id', $this->org->id)->pluck('roles.slug')->all();
        $this->assertSame(['buyer'], $ownOrgRoles);
        $this->assertTrue($target->roles()->wherePivot('organization_id', $this->otherOrg->id)->where('roles.id', $foreign->id)->exists());
    }

    public function test_the_api_role_swap_replaces_only_the_roles_of_the_targets_organization(): void
    {
        $target = $this->users['employee'];
        $foreign = $this->customRole('foreign-role', [], 10, $this->otherOrg);
        $target->roles()->attach($foreign->id, ['organization_id' => $this->otherOrg->id, 'team_id' => null]);

        Sanctum::actingAs($this->users['organization_owner']);
        $this->putJson("/api/users/{$target->id}", ['role_id' => $this->roleId('buyer')])->assertOk();

        $this->assertSame(['buyer'], $target->roles()->wherePivot('organization_id', $this->org->id)->pluck('roles.slug')->all());
        $this->assertTrue($target->roles()->wherePivot('organization_id', $this->otherOrg->id)->where('roles.id', $foreign->id)->exists());
    }

    public function test_role_changes_are_security_audit_events(): void
    {
        $this->putRole($this->users['organization_owner'], $this->users['employee'], $this->roleId('buyer'))->assertSessionHasNoErrors();
        $row = $this->assertAudited('user.role.assigned', $this->users['organization_owner'], ['role' => 'buyer']);
        $this->assertSame('security', $row->category);
    }

    // ---- medium: addToTeam

    public function test_add_to_team_applies_the_role_grant_check_and_writes_existing_columns_only(): void
    {
        $admin = $this->users['admin'];
        $target = $this->users['employee'];
        $team = Team::factory()->create(['organization_id' => $this->org->id]);
        $this->actingAs($admin);

        $call = function (int $roleId) use ($admin, $target, $team) {
            $request = \Illuminate\Http\Request::create('/x', 'POST', ['team_id' => $team->id, 'role_id' => $roleId]);
            $request->setUserResolver(fn () => $admin);

            return app(\App\Http\Controllers\User\UserManagementController::class)->addToTeam($request, $target);
        };

        $call($this->roleId('organization_owner'));
        $this->assertFalse($target->isMemberOfTeam($team));

        $call($this->roleId('buyer'));
        $this->assertTrue($target->fresh()->isMemberOfTeam($team));
    }
}
