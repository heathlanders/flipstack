<?php

namespace Tests\Feature\Policies;

use App\Models\Organization\Organization;
use App\Models\User\User;
use App\Policies\OrganizationPolicy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\SeedsRoleUsers;
use Tests\TestCase;

class OrganizationPolicyTest extends TestCase
{
    use RefreshDatabase;
    use SeedsRoleUsers;

    private OrganizationPolicy $policy;

    private Organization $org;

    private Organization $otherOrg;

    /** @var array<string, User> */
    private array $users;

    private const TOP = ['super_admin', 'organization_owner', 'admin'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedSystemRoles();
        $this->policy = new OrganizationPolicy;
        [$this->org] = $this->makeOrgWithTeam();
        [$this->otherOrg] = $this->makeOrgWithTeam();
        $this->users = $this->makeUsersForEveryRole($this->org);
        $this->users['(no role)'] = User::factory()->create(['organization_id' => $this->org->id, 'is_active' => true]);
    }

    /** Ability => roles allowed (owner/admin always pass hasPermission; super_admin only via its permission list). */
    public static function abilityMatrix(): array
    {
        $everyone = ['super_admin', 'organization_owner', 'admin', 'manager', 'buyer', 'sourcing_specialist',
            'fulfillment_manager', 'lister', 'listing_specialist', 'shipper', 'support_agent', 'employee'];
        $top = self::TOP;

        return [
            'update' => ['update', $top],
            'manageOrganization' => ['manageOrganization', $top],
            'viewOrganizationAnalytics' => ['viewOrganizationAnalytics', $everyone],
            'viewOrganizationAuditLog' => ['viewOrganizationAuditLog', $top],
            'manageUsers' => ['manageUsers', $everyone],
            'createUser' => ['createUser', [...$top, 'manager']],
            'bulkUserActions' => ['bulkUserActions', $top],
            'manageSettings' => ['manageSettings', $top],
            // organization.branding is held by no seeded role: only the owner/admin role bypass applies
            'manageBranding' => ['manageBranding', ['organization_owner', 'admin']],
            'viewBilling' => ['viewBilling', $top],
            'manageBilling' => ['manageBilling', $top],
            'manageIntegrations' => ['manageIntegrations', $top],
            // delete is the one ability admins do NOT get: hasRole('organization_owner') only
            'delete' => ['delete', ['organization_owner']],
            'manageSubscription' => ['manageSubscription', $top],
            'viewUsageStats' => ['viewUsageStats', $everyone],
        ];
    }

    #[DataProvider('abilityMatrix')]
    public function test_ability_per_role_and_cross_org(string $ability, array $allowed): void
    {
        $this->assertAllowedOnly($ability, $this->users, fn ($u) => $this->policy->$ability($u, $this->org), $allowed);

        // The same allowed roles held in ANOTHER organization must be denied on this org
        foreach (array_intersect(['organization_owner', 'admin', 'super_admin'], $allowed) as $slug) {
            $outsider = $this->makeRoleUser($slug, $this->otherOrg);
            $this->assertFalse($this->policy->$ability($outsider, $this->org), "$ability: [$slug] of another org must be denied");
        }
    }

    public function test_view_allows_every_member_of_the_org_and_nobody_else(): void
    {
        foreach ($this->users as $slug => $user) {
            $this->assertTrue($this->policy->view($user, $this->org), "view: [$slug] belongs to the org");
        }
        $this->assertFalse($this->policy->view($this->makeRoleUser('organization_owner', $this->otherOrg), $this->org));
        $this->assertFalse($this->policy->view($this->makeRoleUser('super_admin', $this->otherOrg), $this->org));
    }

    public function test_create_user_denied_when_user_limit_reached(): void
    {
        $this->org->update(['settings' => ['limits' => ['max_users' => 1]]]);
        $this->assertFalse($this->policy->createUser($this->users['organization_owner'], $this->org->fresh()));
    }

    public function test_policy_is_resolved_for_organization_model_via_gate(): void
    {
        // A role Gate::before does not short-circuit goes through the policy
        $this->assertTrue($this->users['manager']->can('view', $this->org));
        $this->assertFalse($this->users['manager']->can('delete', $this->org));
        $this->assertFalse($this->users['manager']->can('view', $this->makeOrgWithTeam()[0]));
    }

    public function test_gate_before_lets_owner_and_admin_skip_the_policy_inside_their_own_org(): void
    {
        // AMBIGUOUS: AuthServiceProvider's Gate::before returns true for organization_owner and (because
        // hasPermission('*') is true for admin) for admin, so through Gate/authorize() an admin passes
        // OrganizationPolicy::delete even though the policy itself reserves it for owners.
        // Pinned as current behaviour; the policy classes themselves are tested directly above.
        $this->assertTrue($this->users['admin']->can('delete', $this->org));
    }

    public function test_gate_before_never_lets_owner_or_admin_reach_another_organization(): void
    {
        $theirs = $this->makeOrgWithTeam()[0];
        foreach (['organization_owner', 'admin'] as $slug) {
            $this->assertFalse($this->users[$slug]->can('view', $theirs), "[$slug] view");
            $this->assertFalse($this->users[$slug]->can('update', $theirs), "[$slug] update");
            $this->assertFalse($this->users[$slug]->can('delete', $theirs), "[$slug] delete");
        }
        $other = $this->makeRoleUser('employee', $theirs);
        $this->assertFalse($this->users['organization_owner']->can('editUser', $other));
    }
}
