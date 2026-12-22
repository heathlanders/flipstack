<?php

namespace Tests\Feature\Policies;

use App\Models\Organization\Organization;
use App\Models\Organization\Team;
use App\Models\User\Role;
use App\Models\User\User;
use App\Policies\TeamPolicy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\SeedsRoleUsers;
use Tests\TestCase;

class TeamPolicyTest extends TestCase
{
    use RefreshDatabase;
    use SeedsRoleUsers;

    private TeamPolicy $policy;

    private Organization $org;

    private Organization $otherOrg;

    private Team $team;

    /** @var array<string, User> */
    private array $users;

    private const TOP = ['super_admin', 'organization_owner', 'admin'];

    private const EVERYONE = ['super_admin', 'organization_owner', 'admin', 'manager', 'buyer', 'sourcing_specialist',
        'fulfillment_manager', 'lister', 'listing_specialist', 'shipper', 'support_agent', 'employee'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedSystemRoles();
        $this->policy = new TeamPolicy;
        [$this->org, $this->team] = $this->makeOrgWithTeam();
        [$this->otherOrg] = $this->makeOrgWithTeam();
        $this->users = $this->makeUsersForEveryRole($this->org, $this->team);
        $this->users['(no role)'] = User::factory()->create(['organization_id' => $this->org->id, 'is_active' => true]);
    }

    private function outsider(string $slug): User
    {
        return $this->makeRoleUser($slug, $this->otherOrg);
    }

    private function addToTeam(User $user, Team $team): void
    {
        $user->userTeams()->attach($team->id, [
            'role_id' => Role::where('slug', 'employee')->value('id'),
            'joined_at' => now(),
            'is_active' => true,
            'permissions' => json_encode([]),
        ]);
    }

    private function assertDeniedForOtherOrg(string $ability, array $args = []): void
    {
        foreach (['organization_owner', 'admin', 'super_admin'] as $slug) {
            $this->assertFalse(
                $this->policy->$ability($this->outsider($slug), ...$args),
                "$ability: [$slug] of another org must be denied"
            );
        }
        // Even somebody who is the lead of the (foreign) team is rejected on org mismatch
        $lead = $this->outsider('employee');
        $this->team->update(['team_lead_id' => $lead->id]);
        $this->assertFalse($this->policy->$ability($lead, ...$args), "$ability: foreign team lead must be denied");
        $this->team->update(['team_lead_id' => null]);
    }

    public function test_view_any(): void
    {
        $this->assertAllowedOnly('viewAny', $this->users, fn ($u) => $this->policy->viewAny($u), self::EVERYONE);
    }

    public function test_view(): void
    {
        $this->assertAllowedOnly('view', $this->users, fn ($u) => $this->policy->view($u, $this->team), self::EVERYONE);
        $this->assertDeniedForOtherOrg('view', [$this->team]);
    }

    public function test_view_for_roleless_user_depends_on_membership_or_leadership_and_does_not_crash(): void
    {
        $roleless = $this->users['(no role)'];
        // Regression: User::isTeamLead() did not exist, so this threw BadMethodCallException
        $this->assertFalse($this->policy->view($roleless, $this->team));

        $this->addToTeam($roleless, $this->team);
        $this->assertTrue($this->policy->view($roleless, $this->team), 'member can view');

        $lonely = User::factory()->create(['organization_id' => $this->org->id, 'is_active' => true]);
        $this->team->update(['team_lead_id' => $lonely->id]);
        $this->assertTrue($this->policy->view($lonely, $this->team), 'lead can view');
    }

    public function test_create(): void
    {
        $this->assertAllowedOnly('create', $this->users, fn ($u) => $this->policy->create($u), self::TOP);
    }

    public function test_create_denied_when_team_limit_reached(): void
    {
        $this->org->update(['settings' => ['limits' => ['max_teams' => 1]]]);
        $this->assertFalse($this->policy->create($this->users['organization_owner']->fresh()));
    }

    public function test_update(): void
    {
        $this->assertAllowedOnly('update', $this->users, fn ($u) => $this->policy->update($u, $this->team), [...self::TOP, 'manager']);
        $this->assertDeniedForOtherOrg('update', [$this->team]);
    }

    public function test_team_lead_gets_team_scoped_abilities_without_a_role_permission(): void
    {
        $lead = $this->users['employee'];
        $this->assertFalse($this->policy->update($lead, $this->team));
        $this->team->update(['team_lead_id' => $lead->id]);

        foreach (['update', 'addMember', 'removeMember', 'invite', 'viewAnalytics', 'manageSettings'] as $ability) {
            $this->assertTrue($this->policy->$ability($lead, $this->team->fresh()), "lead should get $ability");
        }
        $this->assertFalse($this->policy->delete($lead, $this->team->fresh()), 'lead cannot delete the team');

        // ...but only on their OWN team
        $other = Team::factory()->create(['organization_id' => $this->org->id]);
        $this->assertFalse($this->policy->update($lead, $other));
        $this->assertFalse($this->policy->manageSettings($lead, $other));
    }

    public function test_delete(): void
    {
        $this->assertAllowedOnly('delete', $this->users, fn ($u) => $this->policy->delete($u, $this->team), self::TOP);
        $this->assertDeniedForOtherOrg('delete', [$this->team]);
    }

    public function test_add_and_remove_member(): void
    {
        $allowed = [...self::TOP, 'manager'];
        $this->assertAllowedOnly('addMember', $this->users, fn ($u) => $this->policy->addMember($u, $this->team), $allowed);
        $this->assertAllowedOnly('removeMember', $this->users, fn ($u) => $this->policy->removeMember($u, $this->team), $allowed);
        $this->assertDeniedForOtherOrg('addMember', [$this->team]);
        $this->assertDeniedForOtherOrg('removeMember', [$this->team]);
    }

    public function test_manage_member(): void
    {
        $member = $this->makeRoleUser('employee', $this->org, $this->team);
        $others = array_diff_key($this->users, ['employee' => 1]);
        $this->assertAllowedOnly('manageMember', $others, fn ($u) => $this->policy->manageMember($u, $this->team, $member), [...self::TOP, 'manager']);

        $this->assertFalse($this->policy->manageMember($this->users['admin'], $this->team, $this->users['organization_owner']), 'only owners manage owners');
        $this->assertFalse($this->policy->manageMember($this->users['manager'], $this->team, $this->users['organization_owner']));
        $this->assertTrue($this->policy->manageMember($this->users['organization_owner'], $this->team, $this->users['admin']));

        // A member of another org cannot be managed, nor can a foreign admin manage ours
        $foreignMember = $this->makeRoleUser('employee', $this->otherOrg);
        $this->assertFalse($this->policy->manageMember($this->users['organization_owner'], $this->team, $foreignMember));
        $this->assertFalse($this->policy->manageMember($this->outsider('organization_owner'), $this->team, $member));
    }

    public function test_team_lead_cannot_manage_admins_owners_or_other_leads(): void
    {
        $lead = $this->makeRoleUser('employee', $this->org, $this->team);
        $this->team->update(['team_lead_id' => $lead->id]);
        $team = $this->team->fresh();

        $this->assertTrue($this->policy->manageMember($lead, $team, $this->users['buyer']));
        $this->assertFalse($this->policy->manageMember($lead, $team, $this->users['admin']));
        $this->assertFalse($this->policy->manageMember($lead, $team, $this->users['organization_owner']));
    }

    public function test_invite(): void
    {
        $this->assertAllowedOnly('invite', $this->users, fn ($u) => $this->policy->invite($u, $this->team), self::TOP);
        $this->assertDeniedForOtherOrg('invite', [$this->team]);
    }

    public function test_invite_denied_when_team_is_at_capacity(): void
    {
        $this->team->update(['max_members' => 1]);
        $this->addToTeam($this->users['buyer'], $this->team);
        $this->assertTrue($this->team->fresh()->isAtCapacity());
        $this->assertFalse($this->policy->invite($this->users['organization_owner'], $this->team->fresh()));
    }

    public function test_view_analytics(): void
    {
        $this->assertAllowedOnly('viewAnalytics', $this->users, fn ($u) => $this->policy->viewAnalytics($u, $this->team), self::EVERYONE);
        $this->assertDeniedForOtherOrg('viewAnalytics', [$this->team]);
    }

    public function test_manage_settings(): void
    {
        // teams.manage_settings is held by no seeded role, so only owner/admin pass (super_admin has no role bypass here)
        $this->assertAllowedOnly('manageSettings', $this->users, fn ($u) => $this->policy->manageSettings($u, $this->team), ['organization_owner', 'admin']);
        $this->assertDeniedForOtherOrg('manageSettings', [$this->team]);
    }
}
