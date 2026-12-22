<?php

namespace Tests\Feature\Inventory;

use App\Models\Integration\IntegrationCredential;
use App\Models\Organization\Organization;
use App\Services\EbayBrowseService;
use App\Services\EbaySearchResult;
use App\Services\Inventory\PartOutPricingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class PartOutPricingTest extends TestCase
{
    use RefreshDatabase;

    public function test_component_value_comes_from_active_listings_only(): void
    {
        Http::fake();
        $organization = Organization::factory()->create();
        IntegrationCredential::create([
            'organization_id' => $organization->id,
            'platform' => 'ebay',
            'environment' => 'production',
            'is_active' => true,
            'client_id' => 'app-id',
            'client_secret' => 'secret',
        ]);
        $this->mock(EbayBrowseService::class, function ($mock) {
            $mock->shouldReceive('isAvailable')->andReturn(true);
            $mock->shouldReceive('search')->andReturn(new EbaySearchResult([], [['price' => 10], ['price' => 30], ['price' => 20]]));
        });

        [$component] = app(PartOutPricingService::class)->priceComponents([['name' => 'Fan', 'part_number' => 'FAN-1']], $organization->id);

        $this->assertSame(20.0, $component['median_active']);
        $this->assertSame(3, $component['num_active']);
        $this->assertSame('$10.00 - $30.00', $component['price_range']);
        $this->assertArrayNotHasKey('median_sold', $component);
        // The Finding API is retired; nothing may call it
        Http::assertNothingSent();
    }
}
