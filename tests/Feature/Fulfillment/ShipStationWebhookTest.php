<?php

namespace Tests\Feature\Fulfillment;

use App\Jobs\Fulfillment\ProcessShipStationWebhook;
use App\Models\Fulfillment\Order;
use App\Models\Fulfillment\Shipment;
use App\Models\Integration\IntegrationCredential;
use App\Models\Inventory\InventoryLocation;
use App\Models\Organization\Organization;
use App\Models\Organization\Team;
use App\Models\User\Role;
use App\Models\User\User;
use App\Services\Fulfillment\TrackingService;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\Support\AssertsAudits;
use Tests\TestCase;

class ShipStationWebhookTest extends TestCase
{
    use AssertsAudits;
    use RefreshDatabase;

    protected string $token = 'test-webhook-token-0123456789abcdef0123';

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
    }

    protected function makeOrg(string $prefix): array
    {
        $organization = Organization::factory()->create(['sku_prefix' => $prefix, 'sku_prefix_locked' => true]);
        $team = Team::factory()->create(['organization_id' => $organization->id]);

        return [$organization, $team];
    }

    protected function makeCredential(Organization $organization, Team $team, ?string $token): IntegrationCredential
    {
        return IntegrationCredential::create([
            'organization_id' => $organization->id,
            'team_id' => $team->id,
            'platform' => 'shipstation',
            'environment' => 'production',
            'name' => 'ShipStation',
            'client_id' => 'key-'.$organization->id,
            'client_secret' => 'secret-'.$organization->id,
            'is_active' => true,
            'config' => $token ? ['webhook_token' => $token] : [],
        ]);
    }

    protected function makeShipment(Organization $organization, Team $team, string $shipstationOrderId): Shipment
    {
        $location = InventoryLocation::create([
            'organization_id' => $organization->id,
            'team_id' => $team->id,
            'name' => 'Warehouse',
            'code' => 'WH'.$organization->id,
            'postal_code' => '90210',
            'is_active' => true,
        ]);

        $order = Order::create([
            'organization_id' => $organization->id,
            'team_id' => $team->id,
            'marketplace' => 'ebay',
            'marketplace_order_id' => 'SS-'.$organization->id,
            'status' => Order::STATUS_SHIPPED,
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

        return Shipment::create([
            'organization_id' => $organization->id,
            'order_id' => $order->id,
            'location_id' => $location->id,
            'shipment_number' => 'SHP-'.$organization->id,
            'status' => Shipment::STATUS_PENDING,
            'carrier' => 'USPS',
            'service' => 'Priority',
            'shipstation_order_id' => $shipstationOrderId,
            'ship_from_name' => 'Warehouse',
            'ship_from_address_line1' => '1 Warehouse Blvd',
            'ship_from_city' => 'Beverly Hills',
            'ship_from_state' => 'CA',
            'ship_from_postal_code' => '90210',
            'ship_from_country' => 'US',
        ]);
    }

    public function test_tokenless_url_is_not_routed(): void
    {
        [$org, $team] = $this->makeOrg('SSA');
        $this->makeCredential($org, $team, $this->token);
        Http::fake();

        $this->postJson('/webhooks/shipstation', [
            'resource_type' => 'SHIP_NOTIFY',
            'resource_url' => 'https://ssapi.shipstation.com/shipments?batchId=1',
        ])->assertNotFound();

        Queue::assertNothingPushed();
        Http::assertNothingSent();
    }

    public function test_wrong_token_is_rejected(): void
    {
        [$org, $team] = $this->makeOrg('SSB');
        $this->makeCredential($org, $team, $this->token);
        Http::fake();

        $this->postJson('/webhooks/shipstation/wrong-token', [
            'resource_type' => 'SHIP_NOTIFY',
            'resource_url' => 'https://ssapi.shipstation.com/shipments?batchId=1',
        ])->assertNotFound();

        Queue::assertNothingPushed();
        Http::assertNothingSent();
    }

    public function test_inactive_credential_token_is_rejected(): void
    {
        [$org, $team] = $this->makeOrg('SSC');
        $this->makeCredential($org, $team, $this->token)->update(['is_active' => false]);

        $this->postJson("/webhooks/shipstation/{$this->token}", [
            'resource_type' => 'SHIP_NOTIFY',
            'resource_url' => 'https://ssapi.shipstation.com/shipments?batchId=1',
        ])->assertNotFound();

        Queue::assertNothingPushed();
    }

    public static function foreignUrls(): array
    {
        return [
            'other host' => ['https://attacker.example/collect'],
            'suffix host' => ['https://ssapi.shipstation.com.attacker.example/x'],
            'userinfo trick' => ['https://ssapi.shipstation.com@attacker.example/x'],
            'plain http' => ['http://ssapi.shipstation.com/shipments'],
            'internal' => ['http://127.0.0.1:8095/api/health'],
            'user only' => ['https://user@ssapi.shipstation.com/x'],
            'user and pass' => ['https://user:pw@ssapi.shipstation.com/x'],
            'port' => ['https://ssapi.shipstation.com:8443/x'],
        ];
    }

    /**
     * @dataProvider foreignUrls
     */
    public function test_foreign_resource_url_is_rejected(string $url): void
    {
        [$org, $team] = $this->makeOrg('SSD');
        $this->makeCredential($org, $team, $this->token);
        Http::fake();

        $this->postJson("/webhooks/shipstation/{$this->token}", [
            'resource_type' => 'SHIP_NOTIFY',
            'resource_url' => $url,
        ])->assertStatus(422);

        Queue::assertNothingPushed();
        Http::assertNothingSent();
        $this->assertAudited('integration.shipstation.webhook_rejected', null, ['source' => 'webhook']);
    }

    public function test_non_string_resource_url_is_rejected(): void
    {
        [$org, $team] = $this->makeOrg('SSH');
        $this->makeCredential($org, $team, $this->token);

        $this->postJson("/webhooks/shipstation/{$this->token}", [
            'resource_type' => 'SHIP_NOTIFY',
            'resource_url' => ['https://ssapi.shipstation.com/x'],
        ])->assertStatus(400);

        Queue::assertNothingPushed();
    }

    public function test_job_does_nothing_when_credential_deactivated_or_url_foreign(): void
    {
        [$org, $team] = $this->makeOrg('SSI');
        $credential = $this->makeCredential($org, $team, $this->token);
        Http::fake();

        (new ProcessShipStationWebhook('SHIP_NOTIFY', 'https://attacker.example/x', $credential->id))
            ->handle(app(TrackingService::class));

        $credential->update(['is_active' => false]);
        (new ProcessShipStationWebhook('SHIP_NOTIFY', 'https://ssapi.shipstation.com/x', $credential->id))
            ->handle(app(TrackingService::class));

        Http::assertNothingSent();
    }

    protected function makeAdmin(Organization $organization, Team $team): User
    {
        $role = Role::factory()->create([
            'name' => 'Admin',
            'slug' => 'admin',
            'is_system' => true,
            'permissions' => ['admin.access'],
        ]);
        $user = User::factory()->create([
            'organization_id' => $organization->id,
            'current_team_id' => $team->id,
        ]);
        $user->roles()->attach($role->id, ['organization_id' => $organization->id, 'team_id' => null]);

        return $user;
    }

    public function test_saving_credentials_generates_token_once_and_audits(): void
    {
        [$org, $team] = $this->makeOrg('SSJ');
        $admin = $this->makeAdmin($org, $team);
        $this->withoutMiddleware(ValidateCsrfToken::class);
        Http::fake(['ssapi.shipstation.com/*' => Http::response([])]);

        $this->actingAs($admin)->post(route('fulfillment.settings.shipstation'), [
            'api_key' => 'k', 'api_secret' => 's',
        ])->assertSessionHasNoErrors();

        $credential = IntegrationCredential::where('organization_id', $org->id)->where('platform', 'shipstation')->firstOrFail();
        $token = $credential->config['webhook_token'] ?? null;
        $this->assertSame(40, strlen((string) $token));
        $this->assertTrue($credential->is_active);
        Http::assertSent(fn ($request) => $request->hasHeader('Authorization', 'Basic '.base64_encode('k:s')));
        $this->assertAudited('credential.webhook_token.generated', $admin, ['platform' => 'shipstation']);

        $this->actingAs($admin)->post(route('fulfillment.settings.shipstation'), [
            'api_key' => 'k2', 'api_secret' => 's2',
        ])->assertSessionHasNoErrors();

        $this->assertSame($token, $credential->fresh()->config['webhook_token']);
    }

    public function test_settings_page_shows_tokenized_url(): void
    {
        [$org, $team] = $this->makeOrg('SSK');
        $admin = $this->makeAdmin($org, $team);
        $this->makeCredential($org, $team, null);

        $this->actingAs($admin)->get(route('fulfillment.settings.index'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where(
                'shipstationWebhookUrl',
                fn ($url) => str_starts_with($url, url('/webhooks/shipstation/')) && strlen(basename($url)) === 40
            ));
    }

    public function test_valid_webhook_dispatches_job_for_token_owner(): void
    {
        [$org, $team] = $this->makeOrg('SSE');
        $credential = $this->makeCredential($org, $team, $this->token);
        Http::fake();

        $this->postJson("/webhooks/shipstation/{$this->token}", [
            'resource_type' => 'SHIP_NOTIFY',
            'resource_url' => 'https://ssapi.shipstation.com/shipments?batchId=1',
        ])->assertOk();

        Queue::assertPushed(ProcessShipStationWebhook::class, fn ($job) => $job->credentialId === $credential->id);
        Http::assertNothingSent();
    }

    public function test_job_uses_token_owner_credential_and_only_updates_its_shipments(): void
    {
        [$orgA, $teamA] = $this->makeOrg('SSF');
        [$orgB, $teamB] = $this->makeOrg('SSG');
        // Org B is created first-come in the old "any active credential" lookup order.
        $this->makeCredential($orgB, $teamB, 'org-b-token-0123456789abcdef0123456789');
        $credentialA = $this->makeCredential($orgA, $teamA, $this->token);

        $shipmentA = $this->makeShipment($orgA, $teamA, '777');
        $shipmentB = $this->makeShipment($orgB, $teamB, '777');

        Http::fake([
            'ssapi.shipstation.com/*' => Http::response(['shipments' => [[
                'orderId' => 777,
                'trackingNumber' => '9400TEST',
                'shipmentStatus' => 'shipped',
                'carrierCode' => 'usps',
            ]]]),
        ]);

        $job = new ProcessShipStationWebhook('SHIP_NOTIFY', 'https://ssapi.shipstation.com/shipments?batchId=1', $credentialA->id);
        $job->handle(app(TrackingService::class));

        Http::assertSent(fn ($request) => $request->hasHeader('Authorization', 'Basic '.base64_encode("key-{$orgA->id}:secret-{$orgA->id}")));
        $this->assertNotSame(Shipment::STATUS_PENDING, $shipmentA->fresh()->status);
        $this->assertAudited('shipment.updated', null, ['source' => 'webhook']);
        $this->assertSame(Shipment::STATUS_PENDING, $shipmentB->fresh()->status);
    }
}
