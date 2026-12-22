<?php

namespace Tests\Feature\Security;

use App\Actions\Jetstream\AddTeamMember;
use App\Actions\Jetstream\InviteTeamMember;
use App\Models\Inventory\InventoryLocation;
use App\Models\Organization\Organization;
use App\Models\Organization\Team;
use App\Models\System\OnboardingProgress;
use App\Models\User\Role;
use App\Models\User\User;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia;
use Laravel\Sanctum\Sanctum;
use Tests\Support\AssertsAudits;
use Tests\TestCase;

/**
 * Users can only join teams of their own organization, and users.organization_id
 * (not the current team) decides which organization's rows a user sees.
 */
class CrossOrgTeamMembershipTest extends TestCase
{
    use AssertsAudits, RefreshDatabase;

    protected Role $ownerRole;

    protected function setUp(): void
    {
        parent::setUp();
        Gate::before(fn () => true);

        $this->ownerRole = Role::factory()->create(['name' => 'Organization Owner', 'slug' => 'organization_owner', 'is_system' => true]);
    }

    protected function makeUser(Organization $org): User
    {
        $user = User::factory()->create(['organization_id' => $org->id, 'is_active' => true]);
        $user->roles()->attach($this->ownerRole->id, ['organization_id' => $org->id, 'team_id' => null]);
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

    public function test_user_from_another_organization_cannot_be_added_to_team(): void
    {
        $orgA = Organization::factory()->create(['status' => 'active']);
        $orgB = Organization::factory()->create(['status' => 'active']);
        $ownerA = $this->makeUser($orgA);
        $teamA = Team::factory()->create(['organization_id' => $orgA->id, 'user_id' => $ownerA->id]);
        $userB = $this->makeUser($orgB);

        try {
            app(AddTeamMember::class)->add($ownerA, $teamA, $userB->email, 'editor');
            $this->fail('Cross-organization add was not rejected.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('email', $e->errors());
        }

        $this->assertFalse($teamA->fresh()->hasUserWithEmail($userB->email));
    }

    public function test_user_from_same_organization_is_added_and_audited(): void
    {
        $org = Organization::factory()->create(['status' => 'active']);
        $owner = $this->makeUser($org);
        $team = Team::factory()->create(['organization_id' => $org->id, 'user_id' => $owner->id]);
        $member = $this->makeUser($org);

        app(AddTeamMember::class)->add($owner, $team, $member->email, 'editor');

        $this->assertTrue($team->fresh()->hasUserWithEmail($member->email));
        $this->assertAudited('team.member.added', $owner, ['user_id' => $member->id]);
    }

    public function test_existing_user_from_another_organization_cannot_be_invited(): void
    {
        Mail::fake();
        $orgA = Organization::factory()->create(['status' => 'active']);
        $orgB = Organization::factory()->create(['status' => 'active']);
        $ownerA = $this->makeUser($orgA);
        $teamA = Team::factory()->create(['organization_id' => $orgA->id, 'user_id' => $ownerA->id]);
        $userB = $this->makeUser($orgB);

        $this->expectException(ValidationException::class);

        try {
            app(InviteTeamMember::class)->invite($ownerA, $teamA, $userB->email, 'editor');
        } finally {
            $this->assertSame(0, $teamA->teamInvitations()->count());
            Mail::assertNothingSent();
        }
    }

    public function test_user_organization_wins_over_current_team_organization(): void
    {
        $orgA = Organization::factory()->create(['status' => 'active']);
        $orgB = Organization::factory()->create(['status' => 'active']);
        $user = $this->makeUser($orgA);

        // Legacy state: the user's current team belongs to another organization.
        $teamB = Team::factory()->create(['organization_id' => $orgB->id, 'user_id' => $user->id]);
        $user->forceFill(['current_team_id' => $teamB->id])->save();

        InventoryLocation::factory()->create(['organization_id' => $orgA->id, 'name' => 'Own Warehouse']);
        InventoryLocation::factory()->create(['organization_id' => $orgB->id, 'name' => 'Foreign Warehouse']);

        $this->actingAs($user)
            ->get('/inventory/locations')
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->has('locations.data', 1)
                ->where('locations.data.0.name', 'Own Warehouse'));
    }

    public function test_onboarding_cannot_join_team_of_another_organization(): void
    {
        $this->withoutMiddleware(ValidateCsrfToken::class);
        Role::factory()->create(['name' => 'Team Member', 'slug' => 'team_member', 'is_system' => true]);
        $orgA = Organization::factory()->create(['status' => 'active']);
        $orgB = Organization::factory()->create(['status' => 'active']);
        $user = $this->makeUser($orgA);
        OnboardingProgress::where('user_id', $user->id)->update(['completed_at' => null, 'current_step' => 'teams']);
        $ownTeam = Team::factory()->create(['organization_id' => $orgA->id]);
        $foreignTeam = Team::factory()->create(['organization_id' => $orgB->id]);

        $this->actingAs($user)->post('/onboarding/complete-step', [
            'step' => 'teams',
            'data' => ['team_requests' => [$foreignTeam->id, $ownTeam->id]],
        ]);

        $this->assertFalse($user->isMemberOfTeam($foreignTeam));
        $this->assertTrue($user->isMemberOfTeam($ownTeam));
        $this->assertAudited('team.member.added', $user, ['source' => 'onboarding']);
    }

    public function test_team_create_rejects_members_from_another_organization(): void
    {
        $this->withoutMiddleware(ValidateCsrfToken::class);
        $orgA = Organization::factory()->create(['status' => 'active']);
        $orgB = Organization::factory()->create(['status' => 'active']);
        $owner = $this->makeUser($orgA);
        $foreign = $this->makeUser($orgB);

        $this->actingAs($owner)->post('/teams', [
            'name' => 'Pickers',
            'department' => 'fulfillment',
            'team_lead_id' => $foreign->id,
            'initial_members' => [$foreign->id],
        ])->assertSessionHasErrors(['team_lead_id', 'initial_members.0']);

        $this->assertDatabaseMissing('teams', ['name' => 'Pickers']);
    }

    public function test_team_invitation_for_user_of_another_organization_is_not_accepted(): void
    {
        $orgA = Organization::factory()->create(['status' => 'active']);
        $orgB = Organization::factory()->create(['status' => 'active']);
        $teamA = Team::factory()->create(['organization_id' => $orgA->id]);
        $userB = $this->makeUser($orgB);
        $invitation = $teamA->teamInvitations()->create(['email' => $userB->email, 'role' => 'editor']);

        $this->assertFalse($invitation->accept());
        $this->assertNull($invitation->fresh()->accepted_at);
        $this->assertFalse($teamA->fresh()->hasUserWithEmail($userB->email));
    }

    public function test_cannot_switch_to_team_of_another_organization(): void
    {
        $orgA = Organization::factory()->create(['status' => 'active']);
        $orgB = Organization::factory()->create(['status' => 'active']);
        $user = $this->makeUser($orgA);
        $foreignTeam = Team::factory()->create(['organization_id' => $orgB->id, 'user_id' => $user->id]);

        $this->assertFalse($user->switchTeam($foreignTeam));
        $this->assertNotSame($foreignTeam->id, $user->fresh()->current_team_id);
    }

    public function test_marketplace_status_refuses_user_without_organization(): void
    {
        $user = User::factory()->create(['organization_id' => null, 'is_active' => true]);
        Sanctum::actingAs($user, ['*']);

        $this->getJson('/api/marketplace/status')->assertForbidden();
    }
}
