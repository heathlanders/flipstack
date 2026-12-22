<?php

namespace Tests\Feature\Storefront;

use App\Models\Catalog\Category;
use App\Models\Catalog\Product;
use App\Models\Organization\Organization;
use App\Models\System\OnboardingProgress;
use App\Models\User\User;
use App\Models\User\UserActivityLog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/**
 * The public storefront shows the catalog of the subdomain's organization only,
 * and 404s when the request has no organization subdomain.
 */
class StorefrontOrganizationTest extends TestCase
{
    use RefreshDatabase;

    protected Organization $acme;

    protected Organization $other;

    protected function setUp(): void
    {
        parent::setUp();

        $this->acme = Organization::factory()->create(['status' => 'active', 'subdomain' => 'acme']);
        $this->other = Organization::factory()->create(['status' => 'active', 'subdomain' => 'other']);

        $this->makeProduct($this->acme, 'Acme Lamp', 'acme-lamp');
        $this->makeProduct($this->other, 'Other Chair', 'other-chair');
    }

    protected function makeProduct(Organization $org, string $name, string $slug): Product
    {
        $creator = User::factory()->create(['organization_id' => $org->id]);

        return Product::withoutGlobalScopes()->create([
            'organization_id' => $org->id,
            'name' => $name,
            'slug' => $slug,
            'sku' => strtoupper($slug),
            'selling_price' => 20,
            'status' => 'active',
            'condition' => 'NEW',
            'available_quantity' => 3,
            'stock_quantity' => 3,
            'manage_stock' => true,
            'created_by' => $creator->id,
            'gallery_images' => [],
        ]);
    }

    public function test_storefront_without_subdomain_is_404(): void
    {
        $this->get('http://flipstack.test/shop')->assertNotFound();
        $this->get('http://flipstack.test/shop/acme-lamp')->assertNotFound();
    }

    public function test_unknown_subdomain_is_404(): void
    {
        $this->get('http://nobody.flipstack.test/shop')->assertNotFound();
    }

    public function test_guest_sees_only_the_subdomain_catalog(): void
    {
        $this->get('http://acme.flipstack.test/shop')
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('Storefront/Index')
                ->has('products.data', 1)
                ->where('products.data.0.name', 'Acme Lamp'));

        $this->get('http://acme.flipstack.test/shop/acme-lamp')->assertOk();
        $this->get('http://acme.flipstack.test/shop/other-chair')->assertNotFound();
    }

    public function test_signed_in_user_of_another_org_sees_the_subdomain_catalog_not_their_own(): void
    {
        $user = User::factory()->create(['organization_id' => $this->other->id, 'is_active' => true]);
        OnboardingProgress::create([
            'user_id' => $user->id,
            'organization_id' => $this->other->id,
            'started_at' => now()->subHour(),
            'completed_at' => now(),
            'current_step' => 'completed',
            'steps_completed' => ['welcome'],
        ]);

        $this->actingAs($user)
            ->get('http://acme.flipstack.test/shop')
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->has('products.data', 1)
                ->where('products.data.0.name', 'Acme Lamp'));
    }

    public function test_internal_product_fields_are_not_public(): void
    {
        Product::withoutGlobalScopes()->where('slug', 'acme-lamp')->update(['cost_price' => 7.5, 'attributes' => json_encode(['lister_initials' => 'ABC'])]);

        $this->get('http://acme.flipstack.test/shop')
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('products.data.0.name', 'Acme Lamp')
                ->missing('products.data.0.cost_price')
                ->missing('products.data.0.attributes')
                ->missing('products.data.0.created_by'));

        $this->get('http://acme.flipstack.test/shop/acme-lamp')
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('product.name', 'Acme Lamp')
                ->missing('product.cost_price')
                ->missing('product.attributes'));
    }

    public function test_categories_list_only_the_storefront_orgs_root_categories(): void
    {
        foreach ([[$this->acme, 'Lamps'], [$this->other, 'Chairs']] as [$org, $name]) {
            Category::withoutGlobalScopes()->create([
                'organization_id' => $org->id,
                'name' => $name,
                'slug' => strtolower($name),
                'is_active' => true,
                'depth' => 0,
            ]);
        }

        $this->get('http://acme.flipstack.test/shop')
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->has('categories', 1)
                ->where('categories.0.name', 'Lamps'));
    }

    public function test_draft_products_are_hidden(): void
    {
        Product::withoutGlobalScopes()->where('slug', 'acme-lamp')->update(['status' => 'draft']);

        $this->get('http://acme.flipstack.test/shop')
            ->assertInertia(fn (AssertableInertia $page) => $page->has('products.data', 0));
        $this->get('http://acme.flipstack.test/shop/acme-lamp')->assertNotFound();
    }

    public function test_page_view_counts_without_writing_audit_rows(): void
    {
        $before = UserActivityLog::count();

        $this->get('http://acme.flipstack.test/shop/acme-lamp')->assertOk();

        $this->assertSame(1, (int) Product::withoutGlobalScopes()->where('slug', 'acme-lamp')->value('view_count'));
        $this->assertSame($before, UserActivityLog::count());
    }

    public function test_per_page_is_bounded(): void
    {
        $this->get('http://acme.flipstack.test/shop?per_page=100000')
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->where('products.per_page', 48));

        $this->get('http://acme.flipstack.test/shop?per_page=abc')->assertOk();
    }
}
