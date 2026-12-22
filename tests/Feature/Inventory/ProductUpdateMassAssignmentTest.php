<?php

namespace Tests\Feature\Inventory;

use App\Models\Catalog\Category;
use App\Models\Catalog\Product;
use App\Models\Organization\Organization;
use App\Models\Organization\Team;
use App\Models\System\OnboardingProgress;
use App\Models\User\Role;
use App\Models\User\User;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;
use Tests\Support\AssertsAudits;
use Tests\TestCase;

class ProductUpdateMassAssignmentTest extends TestCase
{
    use AssertsAudits;
    use RefreshDatabase;

    protected Organization $org;

    protected Organization $otherOrg;

    protected User $user;

    protected Product $product;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(ValidateCsrfToken::class);
        Queue::fake();
        Gate::before(fn () => true);

        $this->org = Organization::factory()->create(['status' => 'active']);
        $this->otherOrg = Organization::factory()->create(['status' => 'active']);
        $team = Team::factory()->create(['organization_id' => $this->org->id]);

        $role = Role::factory()->create([
            'name' => 'Lister',
            'slug' => 'lister',
            'permissions' => ['inventory.view', 'inventory.update'],
        ]);
        $this->user = User::factory()->create(['organization_id' => $this->org->id, 'current_team_id' => $team->id, 'is_active' => true]);
        $this->user->roles()->attach($role->id, ['organization_id' => $this->org->id, 'team_id' => null]);
        $team->users()->attach($this->user->id, ['role' => 'editor']);
        OnboardingProgress::create([
            'user_id' => $this->user->id,
            'organization_id' => $this->org->id,
            'started_at' => now()->subHour(),
            'completed_at' => now(),
            'current_step' => 'completed',
            'steps_completed' => ['welcome', 'profile', 'organization', 'team'],
        ]);

        $this->product = Product::factory()->create([
            'organization_id' => $this->org->id,
            'category_id' => Category::factory()->create(['organization_id' => $this->org->id])->id,
            'created_by' => $this->user->id,
            'name' => 'Original',
            'type' => 'simple',
            'status' => 'draft',
            'available_quantity' => 3,
            'total_sales' => 7,
        ]);
    }

    protected function forbiddenFields(): array
    {
        return [
            'name' => 'Renamed',
            'organization_id' => $this->otherOrg->id,
            'created_by' => 999999,
            'available_quantity' => 500,
            'reserved_quantity' => 50,
            'total_sales' => 0,
            'is_parted_out' => true,
            'not_a_column' => 'x',
        ];
    }

    protected function assertOnlyNameChanged(): void
    {
        $fresh = Product::withoutGlobalScopes()->find($this->product->id);
        $this->assertSame('Renamed', $fresh->name);
        $this->assertSame($this->org->id, $fresh->organization_id);
        $this->assertSame($this->user->id, $fresh->created_by);
        $this->assertSame(3, (int) $fresh->available_quantity);
        $this->assertSame(7, (int) $fresh->total_sales);
        $this->assertFalse((bool) $fresh->is_parted_out);
    }

    public function test_web_update_ignores_protected_and_unknown_fields(): void
    {
        $this->actingAs($this->user)
            ->put("/inventory/products/{$this->product->id}", $this->forbiddenFields())
            ->assertSessionHasNoErrors()
            ->assertRedirect();

        $this->assertOnlyNameChanged();
        $this->assertAudited('product.updated', $this->user);
    }

    public function test_api_update_ignores_protected_and_unknown_fields(): void
    {
        Sanctum::actingAs($this->user, ['*']);

        $this->putJson("/api/v1/products/{$this->product->id}", $this->forbiddenFields())->assertOk();

        $this->assertOnlyNameChanged();
    }

    public function test_category_from_another_org_is_rejected(): void
    {
        $foreignCategory = Category::factory()->create(['organization_id' => $this->otherOrg->id]);
        Sanctum::actingAs($this->user, ['*']);

        $this->putJson("/api/v1/products/{$this->product->id}", ['category_id' => $foreignCategory->id])
            ->assertStatus(422)
            ->assertJsonValidationErrors('category_id');

        $this->assertNotSame($foreignCategory->id, Product::withoutGlobalScopes()->find($this->product->id)->category_id);
    }

    public function test_edit_form_payload_still_saves(): void
    {
        // Mirrors resources/js/Pages/Inventory/Products/Edit.vue form fields
        $this->actingAs($this->user)
            ->put("/inventory/products/{$this->product->id}", [
                'name' => 'Edited',
                'sku' => $this->product->sku,
                'category_id' => '',
                'short_description' => 'short',
                'description' => 'long',
                'cost_price' => '',
                'selling_price' => '19.99',
                'msrp' => '',
                'weight' => '1.5',
                'length' => '',
                'width' => '',
                'height' => '',
                'stock_quantity' => 2,
                'low_stock_threshold' => 10,
                'track_inventory' => true,
                'manage_stock' => true,
                'status' => 'active',
                'type' => 'digital',
                'marketplace_overrides' => ['ebay' => 'exclude', 'shopify' => 'auto'],
            ])
            ->assertSessionHasNoErrors()
            ->assertRedirect();

        $fresh = Product::withoutGlobalScopes()->find($this->product->id);
        $this->assertSame('Edited', $fresh->name);
        $this->assertSame('digital', $fresh->type);
        $this->assertSame('active', $fresh->status);
        $this->assertSame(['ebay' => 'exclude', 'shopify' => 'auto'], $fresh->marketplace_overrides);
    }
}
