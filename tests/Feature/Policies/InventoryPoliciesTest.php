<?php

namespace Tests\Feature\Policies;

use App\Models\Catalog\Category;
use App\Models\Catalog\Product;
use App\Models\Inventory\InventoryLocation;
use App\Models\Inventory\Supplier;
use App\Models\Organization\Organization;
use App\Models\User\User;
use App\Policies\Inventory\CategoryPolicy;
use App\Policies\Inventory\InventoryLocationPolicy;
use App\Policies\Inventory\ProductPolicy;
use App\Policies\Inventory\SupplierPolicy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\SeedsRoleUsers;
use Tests\TestCase;

/**
 * The four App\Policies\Inventory policies. None is registered with the Gate (auto-discovery does not
 * map App\Models\Catalog\* / Inventory\* to App\Policies\Inventory\*), so they are exercised directly.
 */
class InventoryPoliciesTest extends TestCase
{
    use RefreshDatabase;
    use SeedsRoleUsers;

    private Organization $org;

    private Organization $otherOrg;

    /** @var array<string, User> */
    private array $users;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedSystemRoles();
        [$this->org] = $this->makeOrgWithTeam();
        [$this->otherOrg] = $this->makeOrgWithTeam();
        $this->users = $this->makeUsersForEveryRole($this->org);
    }

    private function foreign(string $slug): User
    {
        return $this->makeRoleUser($slug, $this->otherOrg);
    }

    /**
     * inventory.categories.* / inventory.locations.* are held by no seeded role, so only owner/admin pass
     * (via hasPermission's blanket allowance); super_admin is denied because its list lacks them.
     * AMBIGUOUS: these permission names are not in SystemRoleSeeder, so e.g. a buyer can never pass.
     */
    public function test_category_policy(): void
    {
        $policy = new CategoryPolicy;
        $own = (new Category)->forceFill(['organization_id' => $this->org->id]);
        $theirs = (new Category)->forceFill(['organization_id' => $this->otherOrg->id]);
        $allowed = ['organization_owner', 'admin'];

        $this->assertAllowedOnly('viewAny', $this->users, fn ($u) => $policy->viewAny($u), $allowed);
        $this->assertAllowedOnly('create', $this->users, fn ($u) => $policy->create($u), $allowed);
        foreach (['view', 'update', 'delete'] as $ability) {
            $this->assertAllowedOnly($ability, $this->users, fn ($u) => $policy->$ability($u, $own), $allowed);
            foreach (['organization_owner', 'admin'] as $slug) {
                $this->assertFalse($policy->$ability($this->users[$slug], $theirs), "$ability: [$slug] on another org's category");
                $this->assertFalse($policy->$ability($this->foreign($slug), $own), "$ability: foreign [$slug] on our category");
            }
        }
    }

    public function test_category_policy_honours_a_directly_granted_permission_within_the_org_only(): void
    {
        $policy = new CategoryPolicy;
        $delegate = $this->makeRoleUser('buyer', $this->org, null, ['permissions' => ['inventory.categories.view']]);
        $own = (new Category)->forceFill(['organization_id' => $this->org->id]);
        $theirs = (new Category)->forceFill(['organization_id' => $this->otherOrg->id]);

        $this->assertTrue($policy->viewAny($delegate));
        $this->assertTrue($policy->view($delegate, $own));
        $this->assertFalse($policy->view($delegate, $theirs));
        $this->assertFalse($policy->update($delegate, $own), 'view permission does not imply update');
    }

    public function test_inventory_location_policy(): void
    {
        $policy = new InventoryLocationPolicy;
        $own = (new InventoryLocation)->forceFill(['organization_id' => $this->org->id]);
        $theirs = (new InventoryLocation)->forceFill(['organization_id' => $this->otherOrg->id]);
        $allowed = ['organization_owner', 'admin'];

        $this->assertAllowedOnly('viewAny', $this->users, fn ($u) => $policy->viewAny($u), $allowed);
        $this->assertAllowedOnly('create', $this->users, fn ($u) => $policy->create($u), $allowed);
        foreach (['view', 'update', 'delete', 'restore', 'forceDelete'] as $ability) {
            $this->assertAllowedOnly($ability, $this->users, fn ($u) => $policy->$ability($u, $own), $allowed);
            foreach (['organization_owner', 'admin'] as $slug) {
                $this->assertFalse($policy->$ability($this->users[$slug], $theirs), "$ability: [$slug] on another org's location");
                $this->assertFalse($policy->$ability($this->foreign($slug), $own), "$ability: foreign [$slug] on our location");
            }
        }
    }

    public function test_inventory_location_policy_honours_a_directly_granted_permission_within_the_org_only(): void
    {
        $policy = new InventoryLocationPolicy;
        $delegate = $this->makeRoleUser('lister', $this->org, null, ['permissions' => ['inventory.locations.update']]);
        $own = (new InventoryLocation)->forceFill(['organization_id' => $this->org->id]);
        $theirs = (new InventoryLocation)->forceFill(['organization_id' => $this->otherOrg->id]);

        $this->assertTrue($policy->update($delegate, $own));
        $this->assertFalse($policy->update($delegate, $theirs));
        $this->assertFalse($policy->delete($delegate, $own));
    }

    public function test_product_and_supplier_policies_are_deny_all_scaffolds(): void
    {
        // AMBIGUOUS: both are untouched `make:policy` stubs that return false for everything, even for an owner.
        // They are unregistered, so nothing uses them today; if they get wired up they would lock everyone out.
        $product = (new Product)->forceFill(['organization_id' => $this->org->id]);
        $supplier = (new Supplier)->forceFill(['organization_id' => $this->org->id]);

        foreach ([[new ProductPolicy, $product], [new SupplierPolicy, $supplier]] as [$policy, $model]) {
            foreach ($this->users as $slug => $user) {
                $this->assertFalse($policy->viewAny($user), "viewAny [$slug]");
                $this->assertFalse($policy->create($user), "create [$slug]");
                foreach (['view', 'update', 'delete', 'restore', 'forceDelete'] as $ability) {
                    $this->assertFalse($policy->$ability($user, $model), get_class($policy)." $ability [$slug]");
                }
            }
        }
    }
}
