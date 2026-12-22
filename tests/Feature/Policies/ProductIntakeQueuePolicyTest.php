<?php

namespace Tests\Feature\Policies;

use App\Models\Catalog\ProductIntakeQueue;
use App\Models\Organization\Organization;
use App\Models\Organization\Team;
use App\Models\User\User;
use App\Policies\ProductIntakeQueuePolicy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\SeedsRoleUsers;
use Tests\TestCase;

/**
 * The policy is purely team-scoped: it ignores role entirely.
 */
class ProductIntakeQueuePolicyTest extends TestCase
{
    use RefreshDatabase;
    use SeedsRoleUsers;

    private ProductIntakeQueuePolicy $policy;

    private Organization $org;

    private Team $team;

    private Organization $otherOrg;

    private Team $otherTeam;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedSystemRoles();
        $this->policy = new ProductIntakeQueuePolicy;
        [$this->org, $this->team] = $this->makeOrgWithTeam();
        [$this->otherOrg, $this->otherTeam] = $this->makeOrgWithTeam();
    }

    private function item(?int $teamId): ProductIntakeQueue
    {
        return (new ProductIntakeQueue)->forceFill(['team_id' => $teamId]);
    }

    public function test_every_role_on_the_items_team_is_allowed(): void
    {
        // AMBIGUOUS: no role check at all, so even an employee may delete intake items of their team. Pinned.
        $users = $this->makeUsersForEveryRole($this->org, $this->team);
        $item = $this->item($this->team->id);
        foreach (['view', 'update', 'delete'] as $ability) {
            $this->assertAllowedOnly($ability, $users, fn ($u) => $this->policy->$ability($u, $item), $this->seededRoleSlugs);
        }
    }

    public function test_another_team_in_the_same_org_is_denied_even_for_owner(): void
    {
        $sibling = Team::factory()->create(['organization_id' => $this->org->id]);
        $owner = $this->makeRoleUser('organization_owner', $this->org, $this->team);
        foreach (['view', 'update', 'delete'] as $ability) {
            $this->assertFalse($this->policy->$ability($owner, $this->item($sibling->id)), $ability);
        }
    }

    public function test_user_of_another_org_is_denied_even_with_owner_role(): void
    {
        $item = $this->item($this->team->id);
        foreach (['organization_owner', 'admin', 'super_admin'] as $slug) {
            $outsider = $this->makeRoleUser($slug, $this->otherOrg, $this->otherTeam);
            foreach (['view', 'update', 'delete'] as $ability) {
                $this->assertFalse($this->policy->$ability($outsider, $item), "$ability: [$slug] of another org");
            }
        }
    }

    public function test_user_without_a_current_team_is_denied_and_does_not_crash(): void
    {
        $noTeam = User::factory()->create(['organization_id' => $this->org->id, 'current_team_id' => null]);
        foreach (['view', 'update', 'delete'] as $ability) {
            $this->assertFalse($this->policy->$ability($noTeam, $this->item($this->team->id)), $ability);
            $this->assertFalse($this->policy->$ability($noTeam, $this->item(null)), "$ability on a team-less item");
        }
    }
}
