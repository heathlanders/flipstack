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

class ProductCreateMassAssignmentTest extends TestCase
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
            'permissions' => ['inventory.view', 'inventory.create', 'inventory.update', 'inventory.import'],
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

    protected function payload(array $extra = []): array
    {
        // Mirrors resources/js/Pages/Inventory/Products/Create.vue form fields
        return array_merge([
            'name' => 'New thing',
            'sku' => 'NEW-001',
            'category_id' => '',
            'short_description' => '',
            'description' => '',
            'cost_price' => '',
            'selling_price' => '12.50',
            'msrp' => '',
            'weight' => '',
            'length' => '',
            'width' => '',
            'height' => '',
            'stock_quantity' => 1,
            'low_stock_threshold' => 10,
            'track_inventory' => true,
            'manage_stock' => true,
            'status' => 'draft',
            'type' => 'simple',
        ], $extra);
    }

    protected function forbidden(): array
    {
        return [
            'organization_id' => $this->otherOrg->id,
            'created_by' => 999999,
            'available_quantity' => 500,
            'reserved_quantity' => 50,
            'total_sales' => 9,
            'is_parted_out' => true,
            'not_a_column' => 'x',
        ];
    }

    protected function assertCreatedSafely(): void
    {
        $product = Product::withoutGlobalScopes()->where('sku', 'NEW-001')->firstOrFail();
        $this->assertSame($this->org->id, $product->organization_id);
        $this->assertSame($this->user->id, $product->created_by);
        $this->assertNotSame(500, (int) $product->available_quantity);
        $this->assertSame(0, (int) $product->reserved_quantity);
        $this->assertSame(0, (int) $product->total_sales);
        $this->assertFalse((bool) $product->is_parted_out);
    }

    public function test_web_create_form_payload_saves_and_ignores_protected_fields(): void
    {
        $this->actingAs($this->user)
            ->post('/inventory/products', $this->payload($this->forbidden()))
            ->assertSessionHasNoErrors()
            ->assertRedirect();

        $this->assertCreatedSafely();
        $this->assertAudited('product.created', $this->user);
    }

    public function test_api_create_ignores_protected_fields(): void
    {
        Sanctum::actingAs($this->user, ['*']);

        $this->postJson('/api/v1/products', $this->payload($this->forbidden()))->assertSuccessful();

        $this->assertCreatedSafely();
    }

    public function test_category_from_another_org_is_rejected(): void
    {
        $foreign = Category::factory()->create(['organization_id' => $this->otherOrg->id]);
        Sanctum::actingAs($this->user, ['*']);

        $this->postJson('/api/v1/products', $this->payload(['category_id' => $foreign->id]))
            ->assertStatus(422)
            ->assertJsonValidationErrors('category_id');

        $this->assertNull(Product::withoutGlobalScopes()->where('sku', 'NEW-001')->first());
    }

    public function test_name_and_sku_are_required(): void
    {
        Sanctum::actingAs($this->user, ['*']);

        $this->postJson('/api/v1/products', $this->payload(['name' => '', 'sku' => '']))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['name', 'sku']);
    }

    public function test_bulk_import_rows_go_through_the_same_allow_list(): void
    {
        $foreign = Category::factory()->create(['organization_id' => $this->otherOrg->id]);
        Sanctum::actingAs($this->user, ['*']);

        $this->postJson('/api/v1/products/bulk-import', ['products' => [
            array_merge(['name' => 'Row one', 'sku' => 'NEW-001', 'selling_price' => 5], $this->forbidden()),
            ['name' => 'Row two', 'sku' => 'NEW-002', 'category_id' => $foreign->id],
        ]])->assertOk()->assertJsonPath('results.created', 1)->assertJsonPath('results.failed', 1);

        $this->assertCreatedSafely();
        $this->assertNull(Product::withoutGlobalScopes()->where('sku', 'NEW-002')->first());
    }
}
