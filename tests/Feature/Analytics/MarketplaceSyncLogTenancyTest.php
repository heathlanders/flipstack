<?php

namespace Tests\Feature\Analytics;

use App\Models\Integration\IntegrationCredential;
use App\Models\Organization\Organization;
use App\Models\Organization\Team;
use App\Services\Analytics\BusinessHealthScoreService;
use App\Services\Analytics\MarketplaceHealthService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Sync-log tables have no organization_id; dashboards must reach them through
 * the org's integration credentials, never read them across orgs.
 */
class MarketplaceSyncLogTenancyTest extends TestCase
{
    use RefreshDatabase;

    protected string $day = '2026-11-20';

    protected function seedOrg(int $successes, int $errors, string $errorMessage, int $responseMs): Organization
    {
        $org = Organization::factory()->create(['status' => 'active']);
        $team = Team::factory()->create(['organization_id' => $org->id]);

        foreach (['ebay', 'shopify'] as $platform) {
            $credential = IntegrationCredential::create([
                'organization_id' => $org->id,
                'team_id' => $team->id,
                'platform' => $platform,
                'environment' => 'production',
                'name' => "{$platform} {$org->id}",
                'client_id' => 'id',
                'client_secret' => 'secret',
                'is_active' => true,
            ]);

            foreach ([...array_fill(0, $successes, 'success'), ...array_fill(0, $errors, 'error')] as $status) {
                DB::table("{$platform}_sync_logs")->insert([
                    'integration_credential_id' => $credential->id,
                    'team_id' => $team->id,
                    'operation' => 'update_inventory',
                    'status' => $status,
                    'error_message' => $status === 'error' ? $errorMessage : null,
                    'response_time_ms' => $responseMs,
                    'started_at' => $this->day.' 10:00:00',
                    'created_at' => $this->day.' 10:00:00',
                    'updated_at' => $this->day.' 10:00:00',
                ]);
            }
        }

        return $org;
    }

    protected function marketplaceHealth(Organization $org): MarketplaceHealthService
    {
        return app(MarketplaceHealthService::class)
            ->forOrganization((string) $org->id)
            ->dateRange('2026-11-01', '2026-11-30');
    }

    public function test_marketplace_health_reads_only_the_orgs_sync_logs(): void
    {
        $orgA = $this->seedOrg(successes: 3, errors: 1, errorMessage: 'Org A error', responseMs: 100);
        $this->seedOrg(successes: 20, errors: 7, errorMessage: 'Org B secret error', responseMs: 900);

        $sync = collect($this->marketplaceHealth($orgA)->getSyncHealth('ebay'))->firstWhere('marketplace', 'ebay');
        $this->assertSame(4, $sync['total_syncs']);
        $this->assertSame(1, $sync['error_count']);

        $messages = collect($this->marketplaceHealth($orgA)->getErrorBreakdown())->flatten()->implode(' ');
        $this->assertStringContainsString('Org A error', $messages);
        $this->assertStringNotContainsString('Org B secret error', $messages);

        $trend = $this->marketplaceHealth($orgA)->getResponseTimeTrend();
        $this->assertNotEmpty($trend);
        foreach ($trend as $point) {
            $this->assertEquals(100, $point['avg_response_ms']);
        }
    }

    public function test_business_health_marketplace_score_reads_only_the_orgs_sync_logs(): void
    {
        $orgA = $this->seedOrg(successes: 3, errors: 1, errorMessage: 'a', responseMs: 100);
        $this->seedOrg(successes: 20, errors: 7, errorMessage: 'b', responseMs: 900);

        $service = app(BusinessHealthScoreService::class)
            ->forOrganization((string) $orgA->id)
            ->dateRange('2026-11-01', '2026-11-30');
        $health = (new \ReflectionMethod($service, 'calculateMarketplaceHealth'))->invoke($service);

        // 4 ebay + 4 shopify attempts, 6 successes
        $this->assertSame(8, $health['total_syncs']);
        $this->assertSame(6, $health['successes']);
    }
}
