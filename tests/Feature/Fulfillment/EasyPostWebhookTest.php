<?php

namespace Tests\Feature\Fulfillment;

use App\Jobs\Fulfillment\ProcessTrackingWebhook;
use App\Models\Fulfillment\Order;
use App\Models\Fulfillment\Shipment;
use App\Models\Integration\IntegrationCredential;
use App\Models\Inventory\InventoryLocation;
use App\Models\Organization\Organization;
use App\Models\Organization\Team;
use App\Models\User\Role;
use App\Models\User\User;
use App\Services\Fulfillment\EasyPostService;
use App\Services\Fulfillment\TrackingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\Support\AssertsAudits;
use Tests\TestCase;

class EasyPostWebhookTest extends TestCase
{
    use AssertsAudits;
    use RefreshDatabase;

    protected string $token = 'easypost-token-0123456789abcdef0123456789';

    protected string $secret = 'easypost-secret-0123456789abcdef01234567';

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

    protected function makeCredential(Organization $organization, Team $team, array $config): IntegrationCredential
    {
        return IntegrationCredential::create([
            'organization_id' => $organization->id,
            'team_id' => $team->id,
            'platform' => 'easypost',
            'environment' => 'production',
            'name' => 'EasyPost',
            'client_id' => 'easypost_api_key',
            'client_secret' => 'EZAK-'.$organization->id,
            'is_active' => true,
            'config' => $config,
        ]);
    }

    protected function makeShipment(Organization $organization, Team $team, string $easypostShipmentId): Shipment
    {
        $location = InventoryLocation::create([
            'organization_id' => $organization->id,
            'team_id' => $team->id,
            'name' => 'Warehouse',
            'code' => 'EP'.$organization->id,
            'postal_code' => '90210',
            'is_active' => true,
        ]);

        $order = Order::create([
            'organization_id' => $organization->id,
            'team_id' => $team->id,
            'marketplace' => 'ebay',
            'marketplace_order_id' => 'EP-'.$organization->id,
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
            'shipment_number' => 'SHP-EP-'.$organization->id,
            'status' => Shipment::STATUS_PENDING,
            'carrier' => 'USPS',
            'service' => 'Priority',
            'easypost_shipment_id' => $easypostShipmentId,
            'ship_from_name' => 'Warehouse',
            'ship_from_address_line1' => '1 Warehouse Blvd',
            'ship_from_city' => 'Beverly Hills',
            'ship_from_state' => 'CA',
            'ship_from_postal_code' => '90210',
            'ship_from_country' => 'US',
        ]);
    }

    protected function body(string $shipmentId = 'shp_123'): string
    {
        return json_encode([
            'description' => 'tracker.updated',
            'result' => [
                'tracking_code' => '9400TEST',
                'status' => 'in_transit',
                'shipment_id' => $shipmentId,
            ],
        ]);
    }

    protected function sign(string $body, string $secret): string
    {
        return 'hmac-sha256-hex='.hash_hmac('sha256', $body, $secret);
    }

    protected function postWebhook(string $path, string $body, array $headers = [])
    {
        return $this->call('POST', $path, [], [], [], array_merge([
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
        ], $headers), $body);
    }

    public function test_tokenless_url_is_not_routed(): void
    {
        $body = $this->body();
        $this->postWebhook('/webhooks/easypost', $body, ['HTTP_X_HMAC_SIGNATURE' => $this->sign($body, $this->secret)])
            ->assertNotFound();

        Queue::assertNothingPushed();
    }

    public function test_wrong_token_is_rejected(): void
    {
        [$org, $team] = $this->makeOrg('EPA');
        $this->makeCredential($org, $team, ['webhook_token' => $this->token, 'webhook_secret' => $this->secret]);
        $body = $this->body();

        $this->postWebhook('/webhooks/easypost/wrong-token', $body, ['HTTP_X_HMAC_SIGNATURE' => $this->sign($body, $this->secret)])
            ->assertNotFound();

        Queue::assertNothingPushed();
    }

    public function test_inactive_credential_token_is_rejected(): void
    {
        [$org, $team] = $this->makeOrg('EPI');
        $this->makeCredential($org, $team, ['webhook_token' => $this->token, 'webhook_secret' => $this->secret])
            ->update(['is_active' => false]);
        $body = $this->body();

        $this->postWebhook("/webhooks/easypost/{$this->token}", $body, ['HTTP_X_HMAC_SIGNATURE' => $this->sign($body, $this->secret)])
            ->assertNotFound();

        Queue::assertNothingPushed();
    }

    public function test_signed_non_tracker_event_is_ignored(): void
    {
        [$org, $team] = $this->makeOrg('EPJ');
        $this->makeCredential($org, $team, ['webhook_token' => $this->token, 'webhook_secret' => $this->secret]);
        $body = json_encode(['description' => 'batch.updated', 'result' => []]);

        $this->postWebhook("/webhooks/easypost/{$this->token}", $body, ['HTTP_X_HMAC_SIGNATURE' => $this->sign($body, $this->secret)])
            ->assertOk()
            ->assertJson(['status' => 'ignored']);

        Queue::assertNothingPushed();
    }

    public function test_fails_closed_when_no_secret_configured(): void
    {
        [$org, $team] = $this->makeOrg('EPB');
        $this->makeCredential($org, $team, ['webhook_token' => $this->token]);
        $body = $this->body();

        $this->postWebhook("/webhooks/easypost/{$this->token}", $body, ['HTTP_X_HMAC_SIGNATURE' => $this->sign($body, '')])
            ->assertStatus(401);

        Queue::assertNothingPushed();
    }

    public function test_unsigned_request_is_rejected(): void
    {
        [$org, $team] = $this->makeOrg('EPC');
        $this->makeCredential($org, $team, ['webhook_token' => $this->token, 'webhook_secret' => $this->secret]);

        $this->postWebhook("/webhooks/easypost/{$this->token}", $this->body())->assertStatus(401);

        Queue::assertNothingPushed();
    }

    public function test_bad_signature_is_rejected_and_audited(): void
    {
        [$org, $team] = $this->makeOrg('EPD');
        $this->makeCredential($org, $team, ['webhook_token' => $this->token, 'webhook_secret' => $this->secret]);
        $body = $this->body();

        $this->postWebhook("/webhooks/easypost/{$this->token}", $body, ['HTTP_X_HMAC_SIGNATURE' => $this->sign($body, 'other-secret')])
            ->assertStatus(401);
        // Signature over a different body (tampered payload)
        $this->postWebhook("/webhooks/easypost/{$this->token}", $body, ['HTTP_X_HMAC_SIGNATURE' => $this->sign($this->body('shp_other'), $this->secret)])
            ->assertStatus(401);

        Queue::assertNothingPushed();
        $this->assertAudited('integration.easypost.webhook_rejected', null, ['source' => 'webhook']);
    }

    public function test_valid_signature_dispatches_job_for_token_owner(): void
    {
        [$org, $team] = $this->makeOrg('EPE');
        $this->makeCredential($org, $team, ['webhook_token' => $this->token, 'webhook_secret' => $this->secret]);
        $body = $this->body();

        $this->postWebhook("/webhooks/easypost/{$this->token}", $body, ['HTTP_X_HMAC_SIGNATURE' => $this->sign($body, $this->secret)])
            ->assertOk();

        Queue::assertPushed(ProcessTrackingWebhook::class, fn ($job) => $job->organizationId === $org->id);
    }

    public function test_signature_check_matches_easypost_sdk(): void
    {
        $body = $this->body();
        // EasyPost NFKD-normalizes the secret: the "fi" ligature (U+FB01) becomes "fi"
        $secret = "s\u{FB01}cret";

        $this->assertTrue(EasyPostService::isValidWebhookSignature($body, $this->sign($body, 'sficret'), $secret));
        // The SDK compares the whole header exactly
        $this->assertFalse(EasyPostService::isValidWebhookSignature($body, 'HMAC-SHA256-HEX='.hash_hmac('sha256', $body, 'sficret'), $secret));
        $this->assertFalse(EasyPostService::isValidWebhookSignature($body, null, $secret));
        $this->assertFalse(EasyPostService::isValidWebhookSignature($body, hash_hmac('sha256', $body, 'sficret'), $secret));
        $this->assertFalse(EasyPostService::isValidWebhookSignature($body, $this->sign($body, ''), ''));
    }

    public function test_job_only_updates_token_owner_shipments(): void
    {
        [$orgA, $teamA] = $this->makeOrg('EPF');
        [$orgB, $teamB] = $this->makeOrg('EPG');
        $shipmentB = $this->makeShipment($orgB, $teamB, 'shp_shared');
        $shipmentA = $this->makeShipment($orgA, $teamA, 'shp_shared');

        (new ProcessTrackingWebhook(json_decode($this->body('shp_shared'), true), $orgA->id))
            ->handle(app(TrackingService::class));

        $this->assertSame(Shipment::STATUS_IN_TRANSIT, $shipmentA->fresh()->status);
        $this->assertSame(Shipment::STATUS_PENDING, $shipmentB->fresh()->status);
        $this->assertAudited('shipment.updated', null, ['source' => 'webhook']);
    }

    public function test_job_scopes_tracking_code_lookup_to_token_owner(): void
    {
        [$orgA, $teamA] = $this->makeOrg('EPK');
        [$orgB, $teamB] = $this->makeOrg('EPL');
        $shipmentB = $this->makeShipment($orgB, $teamB, 'shp_b');
        $shipmentB->update(['tracking_number' => '9400SHARED']);
        $shipmentA = $this->makeShipment($orgA, $teamA, 'shp_a');
        $shipmentA->update(['tracking_number' => '9400SHARED']);

        $payload = ['description' => 'tracker.updated', 'result' => ['tracking_code' => '9400SHARED', 'status' => 'in_transit']];
        (new ProcessTrackingWebhook($payload, $orgA->id))->handle(app(TrackingService::class));

        $this->assertSame(Shipment::STATUS_IN_TRANSIT, $shipmentA->fresh()->status);
        $this->assertSame(Shipment::STATUS_PENDING, $shipmentB->fresh()->status);
    }

    public function test_settings_page_shows_tokenized_url_and_secret(): void
    {
        [$org, $team] = $this->makeOrg('EPH');
        $role = Role::factory()->create(['name' => 'Admin', 'slug' => 'admin', 'is_system' => true, 'permissions' => ['admin.access']]);
        $admin = User::factory()->create(['organization_id' => $org->id, 'current_team_id' => $team->id]);
        $admin->roles()->attach($role->id, ['organization_id' => $org->id, 'team_id' => null]);
        $credential = $this->makeCredential($org, $team, []);

        $this->actingAs($admin)->get(route('fulfillment.settings.index'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('webhookUrl', fn ($url) => str_starts_with($url, url('/webhooks/easypost/')) && strlen(basename($url)) === 40)
                ->where('easypostWebhookSecret', $credential->fresh()->config['webhook_secret']));

        $config = $credential->fresh()->config;
        $this->assertSame(40, strlen($config['webhook_secret']));
        $this->assertAudited('credential.webhook_token.generated', $admin, ['platform' => 'easypost']);

        // A second load keeps the same values and writes no second audit row
        $this->actingAs($admin)->get(route('fulfillment.settings.index'))->assertOk();
        $this->assertSame($config, $credential->fresh()->config);
        $this->assertSame(1, \App\Models\User\UserActivityLog::where('action', 'credential.webhook_token.generated')->count());
    }

    public function test_replayed_event_id_is_queued_once(): void
    {
        [$org, $team] = $this->makeOrg('EPM');
        $this->makeCredential($org, $team, ['webhook_token' => $this->token, 'webhook_secret' => $this->secret]);
        $body = json_encode(['id' => 'evt_replay_1', 'description' => 'tracker.updated', 'result' => ['tracking_code' => 'X', 'status' => 'in_transit']]);
        $headers = ['HTTP_X_HMAC_SIGNATURE' => $this->sign($body, $this->secret)];

        $this->postWebhook("/webhooks/easypost/{$this->token}", $body, $headers)->assertOk();
        $this->postWebhook("/webhooks/easypost/{$this->token}", $body, $headers)->assertOk()->assertJson(['status' => 'duplicate']);

        Queue::assertPushed(ProcessTrackingWebhook::class, 1);
    }

    public function test_carrier_update_cannot_reopen_a_delivered_shipment(): void
    {
        [$org, $team] = $this->makeOrg('EPN');
        $shipment = $this->makeShipment($org, $team, 'shp_done');
        $shipment->update(['status' => Shipment::STATUS_DELIVERED]);

        (new ProcessTrackingWebhook(json_decode($this->body('shp_done'), true), $org->id))
            ->handle(app(TrackingService::class));

        $this->assertSame(Shipment::STATUS_DELIVERED, $shipment->fresh()->status);
    }
}
