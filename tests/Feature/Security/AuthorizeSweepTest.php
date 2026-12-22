<?php

namespace Tests\Feature\Security;

use App\Models\Customer\Customer;
use App\Models\Organization\Organization;
use App\Models\Organization\Team;
use App\Models\System\OnboardingProgress;
use App\Models\User\Role;
use App\Models\User\User;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Authorization holes found by the controller sweep. Real gates (no Gate::before override).
 */
class AuthorizeSweepTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(ValidateCsrfToken::class);
    }

    protected function makeUser(Organization $org, Role $role, ?Team $team = null): User
    {
        $user = User::factory()->create(['organization_id' => $org->id, 'current_team_id' => $team?->id, 'is_active' => true]);
        $user->roles()->attach($role->id, ['organization_id' => $org->id, 'team_id' => null]);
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

    protected function role(string $slug, array $permissions, int $level = 10): Role
    {
        return Role::factory()->create([
            'name' => ucfirst($slug),
            'slug' => $slug,
            'is_system' => true,
            'is_active' => true,
            'level' => $level,
            'permissions' => $permissions,
        ]);
    }

    public function test_team_lead_can_change_a_members_team_role(): void
    {
        $org = Organization::factory()->create(['status' => 'active']);
        $team = Team::factory()->create(['organization_id' => $org->id]);
        $staff = $this->role('lister', ['inventory.view', 'teams.view'], 10);
        $lead = $this->makeUser($org, $staff, $team);
        $member = $this->makeUser($org, $staff, $team);
        $team->update(['team_lead_id' => $lead->id]);
        $lead->userTeams()->attach($team->id, ['role_id' => $staff->id, 'joined_at' => now(), 'is_active' => true]);
        $member->userTeams()->attach($team->id, ['role_id' => $staff->id, 'joined_at' => now(), 'is_active' => true]);
        $packer = $this->role('packer', ['inventory.view'], 5);

        $this->actingAs($lead)
            ->put("/teams/{$team->id}/members/{$member->id}/role", ['role_id' => $packer->id])
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $this->assertSame($packer->id, (int) DB::table('user_teams')->where('user_id', $member->id)->where('team_id', $team->id)->value('role_id'));
    }

    public function test_owner_cannot_assign_another_organizations_role(): void
    {
        $orgA = Organization::factory()->create(['status' => 'active']);
        $orgB = Organization::factory()->create(['status' => 'active']);
        $team = Team::factory()->create(['organization_id' => $orgA->id]);
        $owner = $this->makeUser($orgA, $this->role('organization_owner', ['*'], 90), $team);
        $staff = $this->role('lister', ['inventory.view'], 10);
        $member = $this->makeUser($orgA, $staff, $team);
        $member->userTeams()->attach($team->id, ['role_id' => $staff->id, 'joined_at' => now(), 'is_active' => true]);
        $foreignRole = Role::factory()->create([
            'name' => 'B custom', 'slug' => 'b_custom', 'organization_id' => $orgB->id,
            'is_system' => false, 'is_active' => true, 'level' => 1, 'permissions' => ['inventory.view'],
        ]);

        $this->actingAs($owner)
            ->put("/teams/{$team->id}/members/{$member->id}/role", ['role_id' => $foreignRole->id])
            ->assertRedirect()
            ->assertSessionHasErrors('error');

        $this->assertSame($staff->id, (int) DB::table('user_teams')->where('user_id', $member->id)->where('team_id', $team->id)->value('role_id'));
    }

    public function test_import_debug_hides_failed_jobs_from_org_admins(): void
    {
        Http::fake();
        $org = Organization::factory()->create(['status' => 'active']);
        $owner = $this->makeUser($org, $this->role('organization_owner', ['*'], 90));
        DB::table('failed_jobs')->insert([
            'uuid' => (string) \Illuminate\Support\Str::uuid(),
            'connection' => 'redis', 'queue' => 'ebay',
            'payload' => '{"displayName":"App\\\\Jobs\\\\Ebay\\\\ImportEbayInventory","organizationId":999}',
            'exception' => 'other tenant secret detail',
            'failed_at' => now(),
        ]);

        $response = $this->actingAs($owner)->getJson('/marketplaces/ebay/import/debug')->assertOk();

        $this->assertSame([], $response->json('failed_jobs'));
        $this->assertStringNotContainsString('other tenant secret detail', $response->getContent());
    }

    public function test_view_only_user_cannot_merge_or_edit_customers(): void
    {
        $org = Organization::factory()->create(['status' => 'active']);
        $viewer = $this->makeUser($org, $this->role('viewer', ['inventory.view', 'products.view'], 5));
        $a = Customer::factory()->create(['organization_id' => $org->id]);
        $b = Customer::factory()->create(['organization_id' => $org->id]);

        $this->actingAs($viewer)->get('/customers')->assertOk();
        $this->actingAs($viewer)->post('/customers/merge', ['primary_id' => $a->id, 'secondary_id' => $b->id])->assertForbidden();
        $this->actingAs($viewer)->put("/customers/{$a->id}", ['name' => 'X'])->assertForbidden();
        $this->assertNotNull(Customer::find($b->id));
    }
}
