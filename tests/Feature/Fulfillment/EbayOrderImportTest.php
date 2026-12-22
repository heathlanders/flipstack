<?php

namespace Tests\Feature\Fulfillment;

use App\Jobs\Ebay\ProcessEbayNotification;
use App\Jobs\Ebay\ReleaseUnpaidOrders;
use App\Jobs\Fulfillment\SyncSingleEbayOrder;
use App\Jobs\Inventory\PushInventoryToMarketplaces;
use App\Models\Catalog\Product;
use App\Models\Fulfillment\Order;
use App\Models\Integration\IntegrationCredential;
use App\Models\Integration\OAuthToken;
use App\Models\Organization\Organization;
use App\Models\Organization\Team;
use App\Models\User\UserActivityLog;
use App\Services\Fulfillment\OrderSyncService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Tests\Support\AssertsAudits;
use Tests\TestCase;

class EbayOrderImportTest extends TestCase
{
    use AssertsAudits, RefreshDatabase;

    protected function makeCredential(Organization $org): IntegrationCredential
    {
        $team = Team::factory()->create(['organization_id' => $org->id]);

        $credential = IntegrationCredential::create([
            'organization_id' => $org->id,
            'team_id' => $team->id,
            'platform' => 'ebay',
            'environment' => 'production',
            'name' => 'eBay Test',
            'is_active' => true,
            'auto_sync_enabled' => true,
            'client_id' => 'test-client-id',
            'client_secret' => 'test-client-secret',
            'config' => [],
        ]);

        OAuthToken::create([
            'organization_id' => $org->id,
            'team_id' => $team->id,
            'integration_credential_id' => $credential->id,
            'platform' => 'ebay',
            'environment' => 'production',
            'access_token' => 'test-access-token',
            'refresh_token' => 'test-refresh-token',
            'expires_at' => now()->addDays(30),
            'is_active' => true,
        ]);

        return $credential;
    }

    protected function makeProduct(Organization $org, string $sku, int $available): Product
    {
        $product = Product::factory()->create([
            'organization_id' => $org->id,
            'sku' => $sku,
            'type' => 'simple',
            'status' => 'active',
        ]);
        $product->forceFill(['available_quantity' => $available])->saveQuietly();

        return $product;
    }

    protected function ebayOrder(string $orderId, array $lines, bool $paid = true): array
    {
        return [
            'orderId' => $orderId,
            'orderFulfillmentStatus' => 'NOT_STARTED',
            'buyer' => ['username' => 'buyer1'],
            'pricingSummary' => ['priceSubtotal' => ['value' => '30.00', 'currency' => 'USD'], 'total' => ['value' => '30.00', 'currency' => 'USD']],
            'paymentSummary' => ['payments' => $paid ? [['paymentDate' => '2026-11-22T10:00:00.000Z']] : []],
            'fulfillmentStartInstructions' => [['shippingStep' => ['shipTo' => ['fullName' => 'Jane Doe', 'contactAddress' => ['addressLine1' => '1 Main', 'city' => 'Austin', 'stateOrProvince' => 'TX', 'postalCode' => '73301', 'countryCode' => 'US']]]]],
            'lineItems' => array_map(fn ($l, $i) => [
                'lineItemId' => "{$orderId}-L{$i}",
                'legacyItemId' => '111',
                'sku' => $l[0],
                'title' => 'Widget',
                'quantity' => $l[1],
                'lineItemCost' => ['value' => '10.00', 'currency' => 'USD'],
                'total' => ['value' => '10.00', 'currency' => 'USD'],
            ], $lines, array_keys($lines)),
        ];
    }

    protected function setUp(): void
    {
        parent::setUp();
        Bus::fake([PushInventoryToMarketplaces::class]);
    }

    public function test_import_creates_order_items_links_products_and_reserves_inventory(): void
    {
        $org = Organization::factory()->create();
        $credential = $this->makeCredential($org);
        $a = $this->makeProduct($org, 'SKU-A', 10);
        $b = $this->makeProduct($org, 'SKU-B', 5);

        $result = (new OrderSyncService($credential))->importOrder($this->ebayOrder('ORD-1', [['SKU-A', 2], ['SKU-B', 1]]));

        $this->assertTrue($result['created']);
        $order = Order::withoutGlobalScopes()->where('marketplace_order_id', 'ORD-1')->firstOrFail();
        $this->assertSame($org->id, $order->organization_id);
        $this->assertSame($credential->id, $order->credential_id);
        $this->assertCount(2, $order->items);
        $this->assertEqualsCanonicalizing([$a->id, $b->id], $order->items->pluck('product_id')->all());
        $this->assertSame(8, (int) $a->fresh()->available_quantity);
        $this->assertSame(4, (int) $b->fresh()->available_quantity);
        $this->assertSame([2, 1], $order->items->sortByDesc('quantity')->pluck('reserved_quantity')->map(fn ($v) => (int) $v)->values()->all());
        Bus::assertDispatched(PushInventoryToMarketplaces::class, 2);

        $this->assertAudited('order.ebay.imported', null, ['marketplace_order_id' => 'ORD-1']);
        $this->assertAudited('order.inventory.reserved');
        $this->assertAudited('order.created');
        $this->assertNotAudited('order.inventory.oversold');
    }

    public function test_importing_same_order_twice_reserves_once(): void
    {
        $org = Organization::factory()->create();
        $service = new OrderSyncService($this->makeCredential($org));
        $product = $this->makeProduct($org, 'SKU-A', 10);
        $payload = $this->ebayOrder('ORD-2', [['SKU-A', 3]]);

        $first = $service->importOrder($payload);
        $second = $service->importOrder($payload);

        $this->assertTrue($first['created']);
        $this->assertFalse($second['created']);
        $this->assertSame(1, Order::withoutGlobalScopes()->where('marketplace_order_id', 'ORD-2')->count());
        $this->assertSame(1, Order::withoutGlobalScopes()->where('marketplace_order_id', 'ORD-2')->firstOrFail()->items()->count());
        $this->assertSame(7, (int) $product->fresh()->available_quantity);
        $this->assertSame(1, UserActivityLog::where('action', 'order.inventory.reserved')->count());
    }

    public function test_webhook_path_then_poll_does_not_double_reserve(): void
    {
        $org = Organization::factory()->create();
        $credential = $this->makeCredential($org);
        $product = $this->makeProduct($org, 'SKU-A', 10);
        $payload = $this->ebayOrder('ORD-3', [['SKU-A', 4]]);

        Http::fake(['api.ebay.com/sell/fulfillment/v1/order/ORD-3*' => Http::response($payload)]);

        // Webhook handler dispatches SyncSingleEbayOrder; run it synchronously twice (eBay redelivers).
        Bus::fake([PushInventoryToMarketplaces::class, SyncSingleEbayOrder::class]);
        (new ProcessEbayNotification($credential, 'ORDER_CONFIRMATION', ['notification' => ['data' => ['orderId' => 'ORD-3']]]))->handle();
        Bus::assertDispatched(SyncSingleEbayOrder::class);

        $service = new OrderSyncService($credential);
        $service->syncSingleOrder('ORD-3');
        $service->syncSingleOrder('ORD-3');
        $service->importOrder($payload); // poll path

        $this->assertSame(1, Order::withoutGlobalScopes()->where('marketplace_order_id', 'ORD-3')->count());
        $this->assertSame(6, (int) $product->fresh()->available_quantity);
    }

    public function test_oversold_line_is_flagged_not_dropped_and_stock_never_negative(): void
    {
        $org = Organization::factory()->create();
        $service = new OrderSyncService($this->makeCredential($org));
        $product = $this->makeProduct($org, 'SKU-A', 2);

        $service->importOrder($this->ebayOrder('ORD-4', [['SKU-A', 5]]));

        $order = Order::withoutGlobalScopes()->where('marketplace_order_id', 'ORD-4')->firstOrFail();
        $item = $order->items->first();
        $this->assertSame(0, (int) $product->fresh()->available_quantity);
        $this->assertSame(5, (int) $item->quantity, 'order line must be kept at its ordered quantity');
        $this->assertSame(2, (int) $item->reserved_quantity);
        $this->assertStringContainsString('[OVERSOLD]', (string) $order->fresh()->internal_notes);
        $this->assertAudited('order.inventory.oversold', null, ['requested' => 5, 'reserved' => 2, 'shortfall' => 3]);
    }

    public function test_release_unpaid_orders_releases_once(): void
    {
        Carbon::setTestNow('2026-11-23 01:00:00');
        $org = Organization::factory()->create();
        $service = new OrderSyncService($this->makeCredential($org));
        $product = $this->makeProduct($org, 'SKU-A', 10);
        $service->importOrder($this->ebayOrder('ORD-5', [['SKU-A', 3]], paid: false));
        $this->assertSame(7, (int) $product->fresh()->available_quantity);

        $order = Order::withoutGlobalScopes()->where('marketplace_order_id', 'ORD-5')->firstOrFail();

        // Inside the window: untouched.
        (new ReleaseUnpaidOrders(48))->handle();
        $this->assertSame(7, (int) $product->fresh()->available_quantity);

        Order::withoutGlobalScopes()->whereKey($order->id)->update(['created_at' => now()->subHours(49)]);

        (new ReleaseUnpaidOrders(48))->handle();
        (new ReleaseUnpaidOrders(48))->handle();

        $this->assertSame(10, (int) $product->fresh()->available_quantity);
        $this->assertSame(Order::STATUS_CANCELLED, $order->fresh()->status);
        $this->assertSame(1, UserActivityLog::where('action', 'order.inventory.released')->count());
        $row = $this->assertAudited('order.inventory.released', null, ['marketplace_order_id' => 'ORD-5']);
        $this->assertSame('cron', $row->metadata['source'] ?? null);
    }

    public function test_release_only_restores_what_was_actually_reserved(): void
    {
        Carbon::setTestNow('2026-11-23 01:00:00');
        $org = Organization::factory()->create();
        $service = new OrderSyncService($this->makeCredential($org));
        $product = $this->makeProduct($org, 'SKU-A', 2);
        $service->importOrder($this->ebayOrder('ORD-6', [['SKU-A', 5]], paid: false));
        Order::withoutGlobalScopes()->where('marketplace_order_id', 'ORD-6')->update(['created_at' => now()->subHours(49)]);

        (new ReleaseUnpaidOrders(48))->handle();

        $this->assertSame(2, (int) $product->fresh()->available_quantity, 'must not inflate stock beyond what was reserved');
    }

    public function test_same_marketplace_order_id_in_other_org_never_touches_first_orgs_order(): void
    {
        $orgA = Organization::factory()->create();
        $orgB = Organization::factory()->create();
        $serviceA = new OrderSyncService($this->makeCredential($orgA));
        $serviceB = new OrderSyncService($this->makeCredential($orgB));
        $productA = $this->makeProduct($orgA, 'SKU-A', 10);
        $this->makeProduct($orgB, 'SKU-A', 10);

        $serviceA->importOrder($this->ebayOrder('ORD-X', [['SKU-A', 1]]));

        try {
            $serviceB->importOrder($this->ebayOrder('ORD-X', [['SKU-A', 7]]));
        } catch (\Illuminate\Database\QueryException) {
            // orders.marketplace_order_id is globally unique (M4.7): org B cannot create its own copy yet.
        }

        $orderA = Order::withoutGlobalScopes()->where('organization_id', $orgA->id)->where('marketplace_order_id', 'ORD-X')->firstOrFail();
        $this->assertSame(1, $orderA->items()->count());
        $this->assertSame(1, (int) $orderA->items()->first()->quantity, 'org B import must not overwrite org A order lines');
        $this->assertSame(9, (int) $productA->fresh()->available_quantity);
    }

    public function test_two_orgs_can_each_hold_an_order_with_the_same_marketplace_id(): void
    {
        $this->markTestSkipped('M4.7: orders.marketplace_order_id is globally unique; needs a (organization_id, marketplace_order_id) unique migration.');

        $orgA = Organization::factory()->create();
        $orgB = Organization::factory()->create();
        $serviceA = new OrderSyncService($this->makeCredential($orgA));
        $serviceB = new OrderSyncService($this->makeCredential($orgB));
        $this->makeProduct($orgA, 'SKU-A', 10);
        $this->makeProduct($orgB, 'SKU-A', 10);

        $serviceA->importOrder($this->ebayOrder('ORD-Y', [['SKU-A', 1]]));
        $serviceB->importOrder($this->ebayOrder('ORD-Y', [['SKU-A', 1]]));

        $this->assertSame(2, Order::withoutGlobalScopes()->where('marketplace_order_id', 'ORD-Y')->count());
    }
}
