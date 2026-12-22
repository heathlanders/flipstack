<?php

namespace Tests\Feature\Security;

use App\Models\Customer\Customer;
use App\Models\Fulfillment\FulfillmentRoutingRule;
use App\Models\Fulfillment\Order;
use App\Models\Fulfillment\ShippingRule;
use App\Models\Inventory\InventoryBatch;
use App\Models\Inventory\InventoryLocation;
use App\Models\Inventory\Supplier;
use App\Models\Inventory\WarehouseBin;
use App\Models\Inventory\WarehouseZone;
use App\Models\Organization\Organization;
use App\Models\Organization\Team;
use App\Models\Pricing\RepricingRule;
use App\Models\Procurement\PurchaseOrder;
use App\Models\System\OnboardingProgress;
use App\Models\User\Role;
use App\Models\User\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * A user of org B must not read or change org A's procurement, customer, pricing,
 * fulfillment and warehouse records through the real routes (web and mobile API).
 *
 * Replaces the old per-feature "scoped to organization" tests, which only queried
 * with withoutGlobalScopes() and so proved nothing about access.
 */
class CrossOrgFeatureAccessTest extends TestCase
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
        // Bypass route `can:` gates so the request reaches route-model binding and the controller.
        // Tenancy must come from the org scope, never from a policy, or this would mask it.
        Gate::before(fn () => true);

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

    protected function actAs(User $user, bool $api): static
    {
        if ($api) {
            Sanctum::actingAs($user, ['*']);

            return $this;
        }

        return $this->actingAs($user);
    }

    protected function location(): InventoryLocation
    {
        return InventoryLocation::factory()->create(['organization_id' => $this->orgA->id]);
    }

    protected function supplier(): Supplier
    {
        return Supplier::factory()->create(['organization_id' => $this->orgA->id]);
    }

    protected function purchaseOrder(): PurchaseOrder
    {
        return PurchaseOrder::factory()->create([
            'organization_id' => $this->orgA->id,
            'supplier_id' => $this->supplier()->id,
            'location_id' => $this->location()->id,
            'created_by' => $this->userA->id,
            'status' => 'draft',
        ]);
    }

    protected function order(): Order
    {
        return Order::create([
            'organization_id' => $this->orgA->id,
            'team_id' => $this->teamA->id,
            'marketplace' => 'ebay',
            'marketplace_order_id' => 'ORG-A-1',
            'status' => Order::STATUS_PENDING,
            'buyer_username' => 'buyer',
            'buyer_name' => 'Buyer',
            'shipping_address_name' => 'Buyer',
            'shipping_address_line1' => '1 Main St',
            'shipping_city' => 'Los Angeles',
            'shipping_state' => 'CA',
            'shipping_postal_code' => '90001',
            'shipping_country' => 'US',
            'subtotal' => 10,
            'total_amount' => 10,
            'currency' => 'USD',
        ]);
    }

    protected function zone(): WarehouseZone
    {
        return WarehouseZone::create([
            'organization_id' => $this->orgA->id,
            'location_id' => $this->location()->id,
            'name' => 'Org A zone',
            'code' => 'AZ',
            'type' => 'storage',
            'sort_order' => 1,
            'is_active' => true,
        ]);
    }

    protected function bin(): WarehouseBin
    {
        return WarehouseBin::create([
            'zone_id' => $this->zone()->id,
            'code' => 'A1',
            'barcode' => 'BIN-A1',
            'is_active' => true,
            'current_count' => 0,
        ]);
    }

    protected function batch(): InventoryBatch
    {
        return InventoryBatch::factory()->create([
            'organization_id' => $this->orgA->id,
            'supplier_id' => $this->supplier()->id,
            'name' => 'Org A batch',
        ]);
    }

    /**
     * Raw row as stored, bypassing scopes and soft-delete filtering.
     */
    protected function snapshot(Model $model): ?array
    {
        $query = $model::withoutGlobalScopes();
        if (in_array(SoftDeletes::class, class_uses_recursive($model), true)) {
            $query->withTrashed();
        }

        return $query->find($model->getKey())?->getAttributes();
    }

    /**
     * org B gets 404 on every route, the record is untouched, and org A reaches its own record.
     */
    protected function assertIsolated(Model $record, array $routes, array $positive): void
    {
        $before = $this->snapshot($record);
        $this->assertNotNull($before);

        foreach ($routes as [$method, $uri, $api, $payload]) {
            $this->actAs($this->userB, $api)
                ->json($method, sprintf($uri, $record->getKey()), $payload)
                ->assertNotFound("{$method} {$uri} must be 404 for another org");
        }

        $this->assertEquals($before, $this->snapshot($record), 'record must be unchanged after cross-org requests');

        [$uri, $api] = $positive;
        $this->actAs($this->userA, $api)->getJson(sprintf($uri, $record->getKey()))->assertOk();
    }

    public function test_purchase_order_is_isolated(): void
    {
        $po = $this->purchaseOrder();

        $this->assertIsolated($po, [
            ['GET', '/procurement/purchase-orders/%s', false, []],
            ['GET', '/procurement/purchase-orders/%s/edit', false, []],
            ['PUT', '/procurement/purchase-orders/%s', false, ['notes' => 'hijacked']],
            ['DELETE', '/procurement/purchase-orders/%s', false, []],
            ['POST', '/procurement/purchase-orders/%s/submit', false, []],
            ['POST', '/procurement/purchase-orders/%s/cancel', false, []],
            ['GET', '/procurement/purchase-orders/%s/receive', false, []],
            ['GET', '/api/receiving/%s', true, []],
            ['POST', '/api/receiving/%s/complete', true, []],
        ], ['/procurement/purchase-orders/%s', false]);
    }

    public function test_customer_is_isolated(): void
    {
        $customer = Customer::factory()->create(['organization_id' => $this->orgA->id, 'name' => 'Alice']);

        $this->assertIsolated($customer, [
            ['GET', '/customers/%s', false, []],
            ['GET', '/customers/%s/edit', false, []],
            ['PUT', '/customers/%s', false, ['name' => 'hijacked']],
        ], ['/customers/%s', false]);
    }

    public function test_repricing_rule_is_isolated(): void
    {
        $rule = RepricingRule::factory()->create(['organization_id' => $this->orgA->id]);

        $this->assertIsolated($rule, [
            ['GET', '/pricing/repricing/%s/edit', false, []],
            ['PUT', '/pricing/repricing/%s', false, ['name' => 'hijacked']],
            ['POST', '/pricing/repricing/%s/toggle', false, []],
            ['DELETE', '/pricing/repricing/%s', false, []],
        ], ['/pricing/repricing/%s/edit', false]);
    }

    public function test_shipping_rule_is_isolated(): void
    {
        $rule = ShippingRule::factory()->create(['organization_id' => $this->orgA->id]);

        $this->assertIsolated($rule, [
            ['GET', '/fulfillment/shipping-rules/%s/edit', false, []],
            ['PUT', '/fulfillment/shipping-rules/%s', false, ['name' => 'hijacked']],
            ['POST', '/fulfillment/shipping-rules/%s/toggle', false, []],
            ['DELETE', '/fulfillment/shipping-rules/%s', false, []],
        ], ['/fulfillment/shipping-rules/%s/edit', false]);
    }

    public function test_routing_rule_is_isolated(): void
    {
        $rule = FulfillmentRoutingRule::factory()->create(['organization_id' => $this->orgA->id]);

        $this->assertIsolated($rule, [
            ['GET', '/fulfillment/routing/%s/edit', false, []],
            ['PUT', '/fulfillment/routing/%s', false, ['name' => 'hijacked']],
            ['POST', '/fulfillment/routing/%s/toggle', false, []],
            ['DELETE', '/fulfillment/routing/%s', false, []],
        ], ['/fulfillment/routing/%s/edit', false]);
    }

    public function test_order_is_isolated(): void
    {
        $order = $this->order();

        $this->assertIsolated($order, [
            ['GET', '/fulfillment/orders/%s', false, []],
            ['GET', '/fulfillment/orders/%s/audit', false, []],
            ['POST', '/fulfillment/orders/%s/hold', false, ['reason' => 'hijacked']],
            ['POST', '/fulfillment/orders/%s/release', false, []],
            ['POST', '/fulfillment/orders/%s/cancel', false, ['reason' => 'hijacked']],
            ['GET', '/api/fulfillment/orders/%s', true, []],
            ['POST', '/api/fulfillment/orders/%s/hold', true, ['reason' => 'hijacked']],
            ['POST', '/api/fulfillment/orders/%s/release', true, []],
        ], ['/fulfillment/orders/%s', false]);
    }

    public function test_order_is_isolated_on_mobile_api_for_owner(): void
    {
        $order = $this->order();

        $this->actAs($this->userA, true)->getJson("/api/fulfillment/orders/{$order->id}")->assertOk();
    }

    public function test_warehouse_zone_is_isolated(): void
    {
        $zone = $this->zone();

        $this->assertIsolated($zone, [
            ['GET', '/inventory/warehouse/zones/%s', false, []],
            ['PUT', '/inventory/warehouse/zones/%s', false, ['name' => 'hijacked']],
            ['DELETE', '/inventory/warehouse/zones/%s', false, []],
            ['POST', '/inventory/warehouse/zones/%s/generate-bins', false, ['prefix' => 'X', 'aisles' => 1, 'racks' => 1, 'shelves' => 1]],
        ], ['/inventory/warehouse/zones/%s', false]);
    }

    public function test_warehouse_bin_is_isolated(): void
    {
        $bin = $this->bin();

        $this->assertIsolated($bin, [
            ['GET', '/inventory/warehouse/bins/%s', false, []],
            ['PUT', '/inventory/warehouse/bins/%s', false, ['code' => 'HIJACK']],
            ['DELETE', '/inventory/warehouse/bins/%s', false, []],
            ['GET', '/api/bins/%s', true, []],
            ['POST', '/api/bins/%s/assign', true, ['product_id' => 'x', 'quantity' => 1]],
        ], ['/inventory/warehouse/bins/%s', false]);
    }

    public function test_inventory_batch_is_isolated(): void
    {
        $batch = $this->batch();

        $this->assertIsolated($batch, [
            ['GET', '/inventory/batches/%s', false, []],
            ['POST', '/inventory/batches/%s/close', false, []],
            ['POST', '/inventory/batches/%s/items', false, ['product_id' => 'x']],
        ], ['/inventory/batches/%s', false]);
    }
}
