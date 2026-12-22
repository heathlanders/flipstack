<?php

namespace Tests\Feature\IntakeQueue;

use App\Models\Catalog\Category;
use App\Models\Catalog\Product;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;
use Tests\Traits\CreatesIntakeQueueItems;

/**
 * Publishing or completing an intake item gives the product the item's organization.
 */
class IntakeProductCreationTest extends TestCase
{
    use CreatesIntakeQueueItems;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        $this->withoutMiddleware(ValidateCsrfToken::class);
        $this->setUpIntakeQueueTestFixtures();
        $this->actingAs($this->testUser);
    }

    public function test_publish(): void
    {
        $this->post(route('intake-queue.publish', $this->createReadyQueueItem()), [
            'name' => 'Receipt printer',
            'quantity' => 1,
            'list_price' => 40,
            'listing_title' => 'Receipt printer',
            'condition' => 'USED_GOOD',
            'publish_to' => 'ebay',
        ])->assertRedirect(route('inventory.products.show', Product::sole()));

        $this->assertSame($this->testOrganization->id, Product::sole()->organization_id);
    }

    public function test_complete(): void
    {
        $category = Category::factory()->create(['organization_id' => $this->testOrganization->id]);

        $this->post(route('intake-queue.complete', $this->createReadyQueueItem()), [
            'name' => 'Receipt printer',
            'category_id' => $category->id,
            'sku' => 'RP-1',
            'quantity' => 1,
        ])->assertRedirect(route('inventory.products.show', Product::sole()));

        $this->assertSame($this->testOrganization->id, Product::sole()->organization_id);
    }
}
