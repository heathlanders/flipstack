<?php

namespace Tests\Feature\Security;

use App\Models\Catalog\Category;
use App\Models\Organization\Organization;
use App\Models\System\OnboardingProgress;
use App\Models\User\Role;
use App\Models\User\User;
use App\Policies\Inventory\CategoryPolicy;
use App\Services\Inventory\ProductService;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

/**
 * A user without an organization must be refused, never silently placed in org 1.
 */
class OrganizationFallbackTest extends TestCase
{
    use RefreshDatabase;

    protected Role $ownerRole;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(ValidateCsrfToken::class);
        Queue::fake();
        Gate::before(fn () => true);

        $this->ownerRole = Role::factory()->create(['name' => 'Organization Owner', 'slug' => 'organization_owner', 'is_system' => true]);
    }

    protected function makeUser(?int $orgId, ?Organization $roleOrg = null): User
    {
        $roleOrg ??= Organization::factory()->create(['status' => 'active']);
        $user = User::factory()->create(['organization_id' => $orgId, 'is_active' => true]);
        $user->roles()->attach($this->ownerRole->id, ['organization_id' => $roleOrg->id, 'team_id' => null]);
        OnboardingProgress::create([
            'user_id' => $user->id,
            'organization_id' => $orgId ?? $roleOrg->id,
            'started_at' => now()->subHour(),
            'completed_at' => now(),
            'current_step' => 'completed',
            'steps_completed' => ['welcome', 'profile', 'organization', 'team'],
        ]);

        return $user;
    }

    public static function orgFallbackRoutes(): array
    {
        return [
            'products api' => ['GET', '/api/v1/products'],
            'stock levels api' => ['GET', '/api/v1/inventory/levels'],
            'movement locations api' => ['GET', '/api/v1/inventory/locations'],
            'export page' => ['GET', '/inventory/export'],
            'bulk jobs' => ['GET', '/inventory/bulk/jobs'],
            'import page' => ['GET', '/inventory/import'],
            'pricing page' => ['GET', '/inventory/pricing'],
            'marketplace hub' => ['GET', '/marketplaces'],
        ];
    }

    /**
     * @dataProvider orgFallbackRoutes
     */
    public function test_user_without_organization_gets_403(string $method, string $uri): void
    {
        Organization::factory()->create(['status' => 'active']);
        $user = $this->makeUser(null);
        Sanctum::actingAs($user, ['*']);

        $this->json($method, $uri)->assertStatus(403);
    }

    /**
     * Positive control: the same routes work for a user who has an organization.
     *
     * @dataProvider orgFallbackRoutes
     */
    public function test_user_with_organization_is_not_refused(string $method, string $uri): void
    {
        $org = Organization::factory()->create(['status' => 'active']);
        Sanctum::actingAs($this->makeUser($org->id, $org), ['*']);

        $this->assertNotContains($this->json($method, $uri)->status(), [403, 500]);
    }

    public function test_product_service_stores_under_the_users_org_never_org_one(): void
    {
        Organization::factory()->create(['status' => 'active']);
        $org2 = Organization::factory()->create(['status' => 'active']);
        $user = $this->makeUser($org2->id, $org2);
        $category = Category::factory()->create(['organization_id' => $org2->id]);

        $product = app(ProductService::class)->create([
            'name' => 'Regression Widget',
            'sku' => 'REG-1',
            'category_id' => $category->id,
        ], $user);

        $this->assertSame($org2->id, (int) $product->organization_id);
        $this->assertNotSame(1, (int) $product->organization_id);
    }

    public function test_product_service_refuses_user_without_organization(): void
    {
        Organization::factory()->create(['status' => 'active']);
        $user = $this->makeUser(null);

        $this->expectException(HttpException::class);
        app(ProductService::class)->create(['name' => 'Nope', 'sku' => 'NOPE-1'], $user);
    }

    public function test_require_organization_id_returns_id(): void
    {
        $org = Organization::factory()->create(['status' => 'active']);
        $user = User::factory()->make(['organization_id' => $org->id]);

        $this->assertSame($org->id, $user->requireOrganizationId());
    }

    public function test_require_organization_id_aborts_403_when_null(): void
    {
        $user = User::factory()->make(['organization_id' => null]);

        try {
            $user->requireOrganizationId();
            $this->fail('Expected HttpException');
        } catch (HttpException $e) {
            $this->assertSame(403, $e->getStatusCode());
        }
    }

    public function test_category_policy_allows_same_org_and_denies_other_org(): void
    {
        Gate::before(fn () => null);
        $orgA = Organization::factory()->create(['status' => 'active']);
        $orgB = Organization::factory()->create(['status' => 'active']);
        $user = $this->makeUser($orgA->id, $orgA);
        $same = Category::factory()->create(['organization_id' => $orgA->id]);
        $other = Category::factory()->create(['organization_id' => $orgB->id]);

        $policy = new CategoryPolicy;
        $this->assertTrue($policy->view($user, $same));
        $this->assertTrue($policy->update($user, $same));
        $this->assertTrue($policy->delete($user, $same));
        $this->assertFalse($policy->view($user, $other));
        $this->assertFalse($policy->update($user, $other));
        $this->assertFalse($policy->delete($user, $other));
    }
}
