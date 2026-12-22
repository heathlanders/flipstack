<?php

namespace Tests\Feature\Security;

use App\Models\Catalog\Brand;
use App\Models\Catalog\Category;
use App\Models\Catalog\Product;
use App\Models\Catalog\ProductIntakeQueue;
use App\Models\Integration\IntegrationCredential;
use App\Models\Integration\OAuthToken;
use App\Models\Listing\ProductListing;
use App\Models\Organization\Organization;
use App\Models\Organization\OrganizationInvitation;
use App\Models\Organization\Team;
use App\Models\System\OnboardingProgress;
use App\Models\User\Role;
use App\Models\User\User;
use App\Services\OrganizationDefaultDataService;
use App\Services\UserService;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * A user of org B must not see or change org A's catalog rows, on web or API.
 */
class CrossOrgCatalogAccessTest extends TestCase
{
    use RefreshDatabase;

    protected Organization $orgA;

    protected Team $teamA;

    protected User $userA;

    protected User $userB;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(ValidateCsrfToken::class);
        Queue::fake();
        // Bypass route `can:` gates so the test reaches route-model binding and the controller.
        // Tenancy here must come from the org scope, never from a policy, or this would mask it.
        Gate::before(fn () => true);

        // Owners pass every hasPermission() check, so only tenancy can stop the request
        $ownerRole = Role::factory()->create(['name' => 'Organization Owner', 'slug' => 'organization_owner', 'is_system' => true]);

        [$this->orgA, $this->teamA, $this->userA] = $this->makeTenant($ownerRole);
        [, , $this->userB] = $this->makeTenant($ownerRole);
    }

    protected function makeTenant(Role $role): array
    {
        $org = Organization::factory()->create(['status' => 'active']);
        $team = Team::factory()->create(['organization_id' => $org->id]);
        $user = User::factory()->create(['organization_id' => $org->id, 'current_team_id' => $team->id, 'is_active' => true]);
        $user->roles()->attach($role->id, ['organization_id' => $org->id, 'team_id' => null]);
        $team->users()->attach($user->id, ['role' => 'admin']);
        OnboardingProgress::create([
            'user_id' => $user->id,
            'organization_id' => $org->id,
            'started_at' => now()->subHour(),
            'completed_at' => now(),
            'current_step' => 'completed',
            'steps_completed' => ['welcome', 'profile', 'organization', 'team'],
        ]);

        return [$org, $team, $user];
    }

    protected function productA(): Product
    {
        return Product::factory()->create([
            'organization_id' => $this->orgA->id,
            'category_id' => Category::factory()->create(['organization_id' => $this->orgA->id])->id,
            'created_by' => $this->userA->id,
            'name' => 'Org A product',
        ]);
    }

    public static function productRoutes(): array
    {
        return [
            'web show' => ['GET', '/inventory/products/%s', false],
            'web update' => ['PUT', '/inventory/products/%s', false],
            'web destroy' => ['DELETE', '/inventory/products/%s', false],
            'api v1 show' => ['GET', '/api/v1/products/%s', true],
            'api v1 update' => ['PUT', '/api/v1/products/%s', true],
            'api v1 destroy' => ['DELETE', '/api/v1/products/%s', true],
            'mobile show' => ['GET', '/api/products/%s', true],
            'mobile update' => ['PUT', '/api/products/%s', true],
            'mobile destroy' => ['DELETE', '/api/products/%s', true],
        ];
    }

    /**
     * @dataProvider productRoutes
     */
    public function test_other_org_cannot_reach_product(string $method, string $uri, bool $api): void
    {
        $product = $this->productA();

        $this->actAs($this->userB, $api)
            ->json($method, sprintf($uri, $product->id), ['name' => 'hijacked', 'organization_id' => $this->userB->organization_id])
            ->assertNotFound();

        $fresh = Product::withoutGlobalScopes()->withTrashed()->find($product->id);
        $this->assertSame('Org A product', $fresh->name);
        $this->assertSame($this->orgA->id, $fresh->organization_id);
        $this->assertNull($fresh->deleted_at);
    }

    public static function categoryRoutes(): array
    {
        return [
            'web show' => ['GET', '/inventory/categories/%s', false],
            'web update' => ['PUT', '/inventory/categories/%s', false],
            'web destroy' => ['DELETE', '/inventory/categories/%s', false],
            'api v1 show' => ['GET', '/api/v1/categories/%s', true],
            'api v1 update' => ['PUT', '/api/v1/categories/%s', true],
            'api v1 destroy' => ['DELETE', '/api/v1/categories/%s', true],
            'mobile show' => ['GET', '/api/categories/%s', true],
            'mobile update' => ['PUT', '/api/categories/%s', true],
            'mobile destroy' => ['DELETE', '/api/categories/%s', true],
        ];
    }

    /**
     * @dataProvider categoryRoutes
     */
    public function test_other_org_cannot_reach_category(string $method, string $uri, bool $api): void
    {
        $category = Category::factory()->create(['organization_id' => $this->orgA->id, 'name' => 'Org A category']);

        $this->actAs($this->userB, $api)
            ->json($method, sprintf($uri, $category->id), ['name' => 'hijacked'])
            ->assertNotFound();

        $fresh = Category::withoutGlobalScopes()->find($category->id);
        $this->assertNotNull($fresh);
        $this->assertSame('Org A category', $fresh->name);
    }

    public static function intakeRoutes(): array
    {
        return [
            'web show' => ['GET', '/intake-queue/%s', false],
            'web update' => ['PATCH', '/intake-queue/%s', false],
            'api show' => ['GET', '/api/intake-queue/%s', true],
            'mobile update' => ['PATCH', '/api/mobile/intake/%s', true],
        ];
    }

    /**
     * @dataProvider intakeRoutes
     */
    public function test_other_org_cannot_reach_intake_item(string $method, string $uri, bool $api): void
    {
        $item = ProductIntakeQueue::factory()->create([
            'organization_id' => $this->orgA->id,
            'team_id' => $this->teamA->id,
            'captured_by' => $this->userA->id,
            'user_notes' => 'org A note',
        ]);

        $this->actAs($this->userB, $api)
            ->json($method, sprintf($uri, $item->id), ['user_notes' => 'hijacked'])
            ->assertNotFound();

        $this->assertSame('org A note', ProductIntakeQueue::withoutGlobalScopes()->find($item->id)->user_notes);
    }

    public static function credentialRoutes(): array
    {
        return [
            'update' => ['PUT', '/settings/integrations/%s'],
            'destroy' => ['DELETE', '/settings/integrations/%s'],
            'verify' => ['POST', '/settings/integrations/%s/verify'],
        ];
    }

    /**
     * @dataProvider credentialRoutes
     */
    public function test_other_org_cannot_reach_integration_credential(string $method, string $uri): void
    {
        $credential = IntegrationCredential::create([
            'organization_id' => $this->orgA->id,
            'team_id' => $this->teamA->id,
            'platform' => 'easypost',
            'environment' => 'production',
            'name' => 'Org A EasyPost',
            'client_id' => 'easypost_api_key',
            'client_secret' => 'EZAK-secret',
            'is_active' => true,
        ]);

        $this->actAs($this->userB, false)
            ->json($method, sprintf($uri, $credential->id), ['name' => 'hijacked'])
            ->assertNotFound();

        $fresh = IntegrationCredential::withoutGlobalScopes()->find($credential->id);
        $this->assertNotNull($fresh);
        $this->assertSame('Org A EasyPost', $fresh->name);
    }

    public function test_models_without_id_routes_are_scoped_for_signed_in_users(): void
    {
        $brand = Brand::create(['organization_id' => $this->orgA->id, 'name' => 'Org A brand', 'slug' => 'org-a-brand']);
        $credential = IntegrationCredential::create([
            'organization_id' => $this->orgA->id,
            'team_id' => $this->teamA->id,
            'platform' => 'ebay',
            'environment' => 'production',
            'name' => 'Org A eBay',
            'client_id' => 'id',
            'client_secret' => 'secret',
            'is_active' => true,
        ]);
        $token = OAuthToken::withoutEvents(fn () => OAuthToken::forceCreate($this->oauthTokenAttributes($credential)));
        $listing = ProductListing::withoutEvents(fn () => ProductListing::forceCreate($this->listingAttributes($this->productA())));

        $this->actingAs($this->userB);
        $this->assertNull(Brand::find($brand->id));
        $this->assertNull(OAuthToken::find($token->id));
        $this->assertNull(ProductListing::find($listing->id));

        $this->actingAs($this->userA);
        $this->assertNotNull(Brand::find($brand->id));
        $this->assertNotNull(OAuthToken::find($token->id));
        $this->assertNotNull(ProductListing::find($listing->id));
    }

    public function test_scope_hides_other_org_rows_from_queries(): void
    {
        $product = $this->productA();

        $this->actingAs($this->userB);
        $this->assertNull(Product::find($product->id));
        $this->assertNull(Category::find($product->category_id));

        $this->actingAs($this->userA);
        $this->assertNotNull(Product::find($product->id));
    }

    public function test_owning_org_still_reaches_its_rows(): void
    {
        $product = $this->productA();
        $item = ProductIntakeQueue::factory()->create([
            'organization_id' => $this->orgA->id,
            'team_id' => $this->teamA->id,
            'captured_by' => $this->userA->id,
        ]);

        $this->actingAs($this->userA)->get("/inventory/products/{$product->id}")->assertOk();
        $this->actingAs($this->userA)->get("/intake-queue/{$item->id}")->assertOk();
        Sanctum::actingAs($this->userA, ['*']);
        $this->getJson("/api/v1/products/{$product->id}")->assertOk();
        $this->getJson("/api/intake-queue/{$item->id}")->assertOk();
    }

    public function test_user_without_organization_sees_no_tenant_rows(): void
    {
        $item = ProductIntakeQueue::factory()->create([
            'organization_id' => $this->orgA->id,
            'team_id' => $this->teamA->id,
            'captured_by' => $this->userA->id,
        ]);
        $product = $this->productA();
        $orphan = User::factory()->create(['organization_id' => null, 'is_active' => true]);

        Sanctum::actingAs($orphan, ['*']);
        $this->getJson("/api/intake-queue/{$item->id}")->assertNotFound();

        $this->assertNull(Product::find($product->id));
        $this->assertSame(0, ProductIntakeQueue::count());
    }

    public function test_accepting_invitation_while_signed_in_to_another_org_works(): void
    {
        (new OrganizationDefaultDataService)->seedDefaultData($this->orgA);
        $categoryCount = Category::withoutGlobalScopes()->where('organization_id', $this->orgA->id)->count();
        $this->assertGreaterThan(0, $categoryCount);

        $invitation = OrganizationInvitation::create([
            'organization_id' => $this->orgA->id,
            'invited_by_user_id' => $this->userA->id,
            'email' => 'invitee@example.com',
            'roles' => [],
            'expires_at' => now()->addDay(),
        ]);

        $this->actingAs($this->userB);
        $user = app(UserService::class)->acceptInvitation($invitation, [
            'name' => 'Invitee',
            'email' => 'invitee@example.com',
            'password' => 'password',
        ]);

        $this->assertSame($this->orgA->id, $user->organization_id);
        $this->assertNotNull($invitation->fresh()->accepted_at);
        $this->assertSame($categoryCount, Category::withoutGlobalScopes()->where('organization_id', $this->orgA->id)->count());
    }

    protected function actAs(User $user, bool $api): static
    {
        if ($api) {
            Sanctum::actingAs($user, ['*']);

            return $this;
        }

        return $this->actingAs($user);
    }

    protected function oauthTokenAttributes(IntegrationCredential $credential): array
    {
        return [
            'organization_id' => $this->orgA->id,
            'integration_credential_id' => $credential->id,
            'platform' => 'ebay',
            'environment' => 'production',
            'access_token' => 'access',
            'expires_at' => now()->addHour(),
        ];
    }

    protected function listingAttributes(Product $product): array
    {
        return [
            'organization_id' => $this->orgA->id,
            'product_id' => $product->id,
            'platform' => 'ebay',
            'title' => 'Org A listing',
            'description' => 'Org A listing',
            'price' => 10,
            'condition' => 'used',
            'created_by' => $this->userA->id,
        ];
    }
}
