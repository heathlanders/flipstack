<?php

namespace Tests\Feature\Policies;

use App\Models\AI\AiCategoryPrompt;
use App\Models\Organization\Organization;
use App\Models\User\User;
use App\Policies\AI\AiCategoryPromptPolicy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\SeedsRoleUsers;
use Tests\TestCase;

class AiCategoryPromptPolicyTest extends TestCase
{
    use RefreshDatabase;
    use SeedsRoleUsers;

    private AiCategoryPromptPolicy $policy;

    private Organization $org;

    private Organization $otherOrg;

    /** @var array<string, User> */
    private array $users;

    /** ai_prompts.* is held only by the top roles in the seed; owner/admin also pass via the hasPermission shortcut */
    private const TOP = ['super_admin', 'organization_owner', 'admin'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedSystemRoles();
        $this->policy = new AiCategoryPromptPolicy;
        [$this->org] = $this->makeOrgWithTeam();
        [$this->otherOrg] = $this->makeOrgWithTeam();
        $this->users = $this->makeUsersForEveryRole($this->org);
    }

    private function prompt(?int $orgId, bool $system = false): AiCategoryPrompt
    {
        return (new AiCategoryPrompt)->forceFill(['organization_id' => $orgId, 'is_system' => $system]);
    }

    private function foreignOwner(): User
    {
        return $this->makeRoleUser('organization_owner', $this->otherOrg);
    }

    public function test_abilities_without_a_target(): void
    {
        foreach (['viewAny', 'create', 'export', 'import', 'bulkUpdate'] as $ability) {
            $this->assertAllowedOnly($ability, $this->users, fn ($u) => $this->policy->$ability($u), self::TOP);
        }
    }

    public function test_view_and_test_for_own_org_prompt(): void
    {
        $own = $this->prompt($this->org->id);
        $this->assertAllowedOnly('view', $this->users, fn ($u) => $this->policy->view($u, $own), self::TOP);
        $this->assertAllowedOnly('test', $this->users, fn ($u) => $this->policy->test($u, $own), self::TOP);
    }

    public function test_view_system_and_global_prompts(): void
    {
        $system = $this->prompt(null, true);
        $global = $this->prompt(null, false);
        $this->assertAllowedOnly('view(system)', $this->users, fn ($u) => $this->policy->view($u, $system), self::TOP);
        $this->assertAllowedOnly('view(global)', $this->users, fn ($u) => $this->policy->view($u, $global), self::TOP);
    }

    public function test_view_denied_for_other_orgs_prompt_even_for_owner(): void
    {
        $theirs = $this->prompt($this->otherOrg->id);
        $this->assertFalse($this->policy->view($this->users['organization_owner'], $theirs));
        $this->assertFalse($this->policy->test($this->users['organization_owner'], $theirs));
        $this->assertTrue($this->policy->view($this->foreignOwner(), $theirs), 'the owning org can');
    }

    public function test_mutations_on_own_org_prompt(): void
    {
        $own = $this->prompt($this->org->id);
        foreach (['update', 'delete', 'restore', 'forceDelete'] as $ability) {
            $this->assertAllowedOnly($ability, $this->users, fn ($u) => $this->policy->$ability($u, $own), self::TOP);
        }
    }

    public function test_mutations_denied_on_system_prompts_for_everyone(): void
    {
        $system = $this->prompt(null, true);
        foreach (['update', 'delete', 'restore', 'forceDelete'] as $ability) {
            foreach ($this->users as $slug => $user) {
                $this->assertFalse($this->policy->$ability($user, $system), "$ability on a system prompt: [$slug] must be denied");
            }
        }
    }

    public function test_mutations_denied_on_other_orgs_prompt(): void
    {
        $theirs = $this->prompt($this->otherOrg->id);
        foreach (['update', 'delete', 'restore', 'forceDelete'] as $ability) {
            foreach (['organization_owner', 'admin', 'super_admin'] as $slug) {
                $this->assertFalse($this->policy->$ability($this->users[$slug], $theirs), "$ability: [$slug] of another org must be denied");
            }
        }
    }

    public function test_duplicate_needs_create_permission_and_visibility(): void
    {
        $own = $this->prompt($this->org->id);
        $this->assertAllowedOnly('duplicate(own)', $this->users, fn ($u) => $this->policy->duplicate($u, $own), self::TOP);
        $this->assertAllowedOnly('duplicate(system)', $this->users, fn ($u) => $this->policy->duplicate($u, $this->prompt(null, true)), self::TOP);
    }

    public function test_duplicate_cannot_copy_another_orgs_private_prompt(): void
    {
        // Regression: duplicate() only checked the create permission, so an owner of org A could copy org B's prompt body
        $theirs = $this->prompt($this->otherOrg->id);
        foreach (['organization_owner', 'admin', 'super_admin'] as $slug) {
            $this->assertFalse($this->policy->duplicate($this->users[$slug], $theirs), "[$slug] of another org must be denied");
        }
    }

    public function test_policy_is_resolved_via_gate(): void
    {
        $this->assertFalse($this->users['manager']->can('view', $this->prompt($this->org->id)), 'no ai_prompts.view');
    }
}
