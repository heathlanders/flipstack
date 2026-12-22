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
}
