<?php

namespace Tests\Feature\Fulfillment;

use App\Jobs\Amazon\ProcessAmazonNotification;
use App\Jobs\Analytics\CalculateOrderFinancials;
use App\Jobs\Inventory\PushInventoryToMarketplaces;
use App\Jobs\Shopify\ProcessShopifyWebhook;
use App\Models\Catalog\Product;
use App\Models\Fulfillment\Order;
use App\Models\Integration\IntegrationCredential;
use App\Models\Integration\OAuthToken;
use App\Models\Organization\Organization;
use App\Models\Organization\Team;
use App\Services\Fulfillment\AmazonOrderSyncService;
use App\Services\Fulfillment\ShopifyOrderSyncService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\Support\AssertsAudits;
use Tests\TestCase;

class OrderIdentityPerOrgTest extends TestCase
{
    use AssertsAudits, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake([PushInventoryToMarketplaces::class, CalculateOrderFinancials::class]);
    }

    protected function makeCredential(Organization $org, string $platform, array $config = []): IntegrationCredential
    {
        $team = Team::factory()->create(['organization_id' => $org->id]);

        $credential = IntegrationCredential::create([
            'organization_id' => $org->id,
            'team_id' => $team->id,
            'platform' => $platform,
            'environment' => 'production',
            'name' => ucfirst($platform).' Test',
            'is_active' => true,
            'auto_sync_enabled' => true,
            'client_id' => 'test-client-id',
            'client_secret' => 'test-client-secret',
            'config' => $config,
        ]);

        OAuthToken::create([
            'organization_id' => $org->id,
            'team_id' => $team->id,
            'integration_credential_id' => $credential->id,
            'platform' => $platform,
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

    protected function shopifyPayload(string $id, string $sku, int $qty, array $extra = []): array
    {
        return array_merge([
            'id' => $id,
            'name' => '#1001',
            'email' => 'customer@example.com',
            'financial_status' => 'paid',
            'fulfillment_status' => null,
            'line_items' => [[
                'id' => 111,
                'variant_id' => 222,
                'product_id' => 333,
                'title' => 'Widget',
                'quantity' => $qty,
                'price' => '10.00',
                'sku' => $sku,
            ]],
            'total_price' => (string) (10 * $qty),
            'currency' => 'USD',
            'created_at' => now()->toIso8601String(),
        ], $extra);
    }

    protected function amazonPayload(string $id, string $sku, int $qty, array $extra = []): array
    {
        return array_merge([
            'AmazonOrderId' => $id,
            'PurchaseDate' => now()->toIso8601String(),
            'LastUpdateDate' => now()->toIso8601String(),
            'OrderStatus' => 'Unshipped',
            'OrderTotal' => ['Amount' => (string) (10 * $qty), 'CurrencyCode' => 'USD'],
            'ShippingAddress' => ['Name' => 'Jane', 'AddressLine1' => '1 Main', 'City' => 'Portland', 'StateOrRegion' => 'OR', 'PostalCode' => '97201', 'CountryCode' => 'US'],
            'BuyerInfo' => ['BuyerEmail' => 'buyer@example.com'],
            'OrderItems' => [[
                'OrderItemId' => 'item-001',
                'SellerSKU' => $sku,
                'ASIN' => 'B000000001',
                'Title' => 'Widget',
                'QuantityOrdered' => $qty,
                'ItemPrice' => ['Amount' => '10.00', 'CurrencyCode' => 'USD'],
            ]],
        ], $extra);
    }

    protected function ordersFor(string $marketplaceOrderId, Organization $org)
    {
        return Order::withoutGlobalScopes()
            ->where('organization_id', $org->id)
            ->where('marketplace_order_id', $marketplaceOrderId)
            ->get();
    }

    public function test_shopify_same_order_id_in_two_orgs_yields_two_orders(): void
    {
        $orgA = Organization::factory()->create();
        $orgB = Organization::factory()->create();
        $productA = $this->makeProduct($orgA, 'SKU-A', 10);
        $productB = $this->makeProduct($orgB, 'SKU-A', 10);

        (new ShopifyOrderSyncService($this->makeCredential($orgA, 'shopify')))->importOrder($this->shopifyPayload('9001', 'SKU-A', 1));
        (new ShopifyOrderSyncService($this->makeCredential($orgB, 'shopify')))->importOrder($this->shopifyPayload('9001', 'SKU-A', 3));

        $this->assertSame(2, Order::withoutGlobalScopes()->where('marketplace_order_id', '9001')->count());
        $orderA = $this->ordersFor('9001', $orgA)->sole();
        $orderB = $this->ordersFor('9001', $orgB)->sole();
        $this->assertSame(1, (int) $orderA->items()->first()->quantity);
        $this->assertSame(3, (int) $orderB->items()->first()->quantity);
        $this->assertSame(9, (int) $productA->fresh()->available_quantity);
        $this->assertSame(7, (int) $productB->fresh()->available_quantity);
    }

    public function test_amazon_same_order_id_in_two_orgs_yields_two_orders(): void
    {
        $orgA = Organization::factory()->create();
        $orgB = Organization::factory()->create();
        $productA = $this->makeProduct($orgA, 'SKU-A', 10);
        $productB = $this->makeProduct($orgB, 'SKU-A', 10);
        $credA = $this->makeCredential($orgA, 'amazon', ['amazon_marketplace_id' => 'ATVPDKIKX0DER']);
        $credB = $this->makeCredential($orgB, 'amazon', ['amazon_marketplace_id' => 'ATVPDKIKX0DER']);

        (new AmazonOrderSyncService($credA))->importOrder($this->amazonPayload('111-1', 'SKU-A', 1));
        (new AmazonOrderSyncService($credB))->importOrder($this->amazonPayload('111-1', 'SKU-A', 3));

        $this->assertSame(2, Order::withoutGlobalScopes()->where('marketplace_order_id', '111-1')->count());
        $this->assertSame(1, (int) $this->ordersFor('111-1', $orgA)->sole()->items()->first()->quantity);
        $this->assertSame(3, (int) $this->ordersFor('111-1', $orgB)->sole()->items()->first()->quantity);
        $this->assertSame(9, (int) $productA->fresh()->available_quantity);
        $this->assertSame(7, (int) $productB->fresh()->available_quantity);
    }

    public function test_shopify_webhooks_for_org_b_do_not_touch_org_as_order(): void
    {
        $orgA = Organization::factory()->create();
        $orgB = Organization::factory()->create();
        $product = $this->makeProduct($orgA, 'SKU-A', 10);
        $credA = $this->makeCredential($orgA, 'shopify', ['shop_domain' => 'a.myshopify.com']);
        $this->makeCredential($orgB, 'shopify', ['shop_domain' => 'b.myshopify.com']);

        (new ShopifyOrderSyncService($credA))->importOrder($this->shopifyPayload('9002', 'SKU-A', 2));
        $orderA = $this->ordersFor('9002', $orgA)->sole();
        $this->assertSame(8, (int) $product->fresh()->available_quantity);

        $updated = $this->shopifyPayload('9002', 'SKU-A', 2, ['shipping_address' => ['address1' => 'Hijacked St', 'city' => 'Nowhere']]);
        (new ProcessShopifyWebhook('orders/updated', 'b.myshopify.com', $updated))->handle();
        (new ProcessShopifyWebhook('orders/cancelled', 'b.myshopify.com', $updated))->handle();

        $orderA->refresh();
        $this->assertNotSame(Order::STATUS_CANCELLED, $orderA->status);
        $this->assertNotSame('Hijacked St', $orderA->shipping_address_line1);
        $this->assertSame(8, (int) $product->fresh()->available_quantity, 'org A stock must not be restored by org B webhook');
    }

    public function test_amazon_status_change_for_org_b_does_not_touch_org_as_order(): void
    {
        $orgA = Organization::factory()->create();
        $orgB = Organization::factory()->create();
        $this->makeProduct($orgA, 'SKU-A', 10);
        $credA = $this->makeCredential($orgA, 'amazon', ['amazon_marketplace_id' => 'ATVPDKIKX0DER']);
        $credB = $this->makeCredential($orgB, 'amazon', ['amazon_marketplace_id' => 'ATVPDKIKX0DER']);

        (new AmazonOrderSyncService($credA))->importOrder($this->amazonPayload('111-2', 'SKU-A', 1));
        $orderA = $this->ordersFor('111-2', $orgA)->sole();

        (new ProcessAmazonNotification($credB, 'ORDER_STATUS_CHANGE', ['AmazonOrderId' => '111-2', 'OrderStatus' => 'Canceled']))->handle();

        $this->assertNotSame(Order::STATUS_CANCELLED, $orderA->fresh()->status);
    }

    public function test_oversold_shopify_import_records_reserved_quantity_and_flags_order(): void
    {
        $org = Organization::factory()->create();
        $product = $this->makeProduct($org, 'SKU-A', 2);

        (new ShopifyOrderSyncService($this->makeCredential($org, 'shopify')))->importOrder($this->shopifyPayload('9003', 'SKU-A', 5));

        $order = $this->ordersFor('9003', $org)->sole();
        $this->assertSame(2, (int) $order->items()->first()->reserved_quantity);
        $this->assertSame(0, (int) $product->fresh()->available_quantity);
        $this->assertStringContainsString('[OVERSOLD]', (string) $order->internal_notes);
        $this->assertAudited('order.inventory.oversold', null, ['requested' => 5, 'reserved' => 2, 'shortfall' => 3, 'source' => 'shopify_sync']);
        $this->assertAudited('order.inventory.reserved', null, ['oversold_lines' => 1, 'source' => 'shopify_sync']);
    }

    public function test_oversold_amazon_import_records_reserved_quantity_and_flags_order(): void
    {
        $org = Organization::factory()->create();
        $product = $this->makeProduct($org, 'SKU-A', 2);
        $cred = $this->makeCredential($org, 'amazon', ['amazon_marketplace_id' => 'ATVPDKIKX0DER']);

        (new AmazonOrderSyncService($cred))->importOrder($this->amazonPayload('111-3', 'SKU-A', 5));

        $order = $this->ordersFor('111-3', $org)->sole();
        $this->assertSame(2, (int) $order->items()->first()->reserved_quantity);
        $this->assertSame(0, (int) $product->fresh()->available_quantity);
        $this->assertStringContainsString('[OVERSOLD]', (string) $order->internal_notes);
        $this->assertAudited('order.inventory.oversold', null, ['requested' => 5, 'reserved' => 2, 'shortfall' => 3, 'source' => 'amazon_sync']);
    }

    public function test_shopify_cancellation_restores_reserved_not_requested_quantity(): void
    {
        $org = Organization::factory()->create();
        $product = $this->makeProduct($org, 'SKU-A', 2);
        $cred = $this->makeCredential($org, 'shopify', ['shop_domain' => 'c.myshopify.com']);

        (new ShopifyOrderSyncService($cred))->importOrder($this->shopifyPayload('9004', 'SKU-A', 5));
        (new ProcessShopifyWebhook('orders/cancelled', 'c.myshopify.com', $this->shopifyPayload('9004', 'SKU-A', 5)))->handle();

        $this->assertSame(2, (int) $product->fresh()->available_quantity, 'must not inflate stock beyond what was reserved');
    }
}
