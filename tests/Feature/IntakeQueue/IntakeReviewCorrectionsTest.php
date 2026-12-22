<?php

namespace Tests\Feature\IntakeQueue;

use App\Models\Catalog\ProductAiAnalysis;
use App\Models\Catalog\ProductIntakeQueue;
use App\Models\Organization\Organization;
use App\Models\System\OnboardingProgress;
use App\Models\User\User;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\Support\AssertsAudits;
use Tests\TestCase;
use Tests\Traits\CreatesIntakeQueueItems;

/**
 * A review leaves a record of who checked the AI answer and what they changed.
 */
class IntakeReviewCorrectionsTest extends TestCase
{
    use AssertsAudits;
    use CreatesIntakeQueueItems;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        $this->withoutMiddleware(ValidateCsrfToken::class);
        $this->setUpIntakeQueueTestFixtures();
    }

    private function researchedItem(): ProductIntakeQueue
    {
        $item = $this->createReadyQueueItem(['enriched_data' => ['research_data' => [
            'product_identity' => ['title' => 'Protech PC power supply', 'brand' => 'Protech', 'model' => 'PSU-1', 'mpn' => '62-24164-01', 'upc' => '012345678905'],
            'product_details' => ['specifications' => ['Type' => 'Power supply', 'Voltage' => '24 V']],
            'market_pricing' => ['recommended_list_price' => 40],
        ]]]);
        $analysis = ProductAiAnalysis::create(['queue_item_id' => $item->id, 'analysis_type' => 'enhanced_research', 'raw_response' => []]);
        $item->update(['ai_analysis_id' => $analysis->id]);

        return $item->fresh();
    }

    private function payload(array $overrides = []): array
    {
        return array_merge([
            'name' => 'Protech PC power supply',
            'brand' => 'protech ',
            'model' => 'PSU-1',
            'mpn' => '62-24164-01',
            'upc' => '012345678905',
            'quantity' => 1,
            'list_price' => 40.00,
            'listing_title' => 'Any title',
            'item_specifics' => ['Type' => 'Power supply', 'Voltage' => '24 V'],
            'condition' => 'USED_GOOD',
            'publish_to' => 'ebay',
        ], $overrides);
    }

    public function test_publish_records_reviewer_and_each_changed_field(): void
    {
        $item = $this->researchedItem();

        $this->actingAs($this->testUser)->post(route('intake-queue.publish', $item), $this->payload([
            'name' => 'Rheem furnace ignition control',
            'model' => null,
            'list_price' => 55,
            'item_specifics' => ['type' => 'Ignition control', 'Voltage' => '24 V'],
        ]))->assertSessionHasNoErrors()->assertRedirect();

        $analysis = $item->fresh()->aiAnalysis;
        $this->assertSame($this->testUser->id, $analysis->reviewed_by);
        $this->assertNotNull($analysis->reviewed_at);
        $this->assertSame('corrected', $analysis->verification_status);
        $this->assertEquals([
            'title' => ['model' => 'Protech PC power supply', 'human' => 'Rheem furnace ignition control'],
            'model' => ['model' => 'PSU-1', 'human' => null],
            'price' => ['model' => 40, 'human' => 55],
            'item_specifics.type' => ['model' => 'Power supply', 'human' => 'Ignition control'],
        ], $analysis->user_corrections);

        $this->assertAudited('product.intake.ai_reviewed', $this->testUser, ['queue_id' => $item->id, 'status' => 'corrected', 'source' => 'web']);
    }

    public function test_unchanged_answer_is_verified_and_case_or_spacing_is_no_correction(): void
    {
        $item = $this->researchedItem();

        $this->actingAs($this->testUser)->post(route('intake-queue.publish-with-ebay', $item), $this->payload())->assertSessionHasNoErrors()->assertRedirect();

        $analysis = $item->fresh()->aiAnalysis;
        $this->assertSame('verified', $analysis->verification_status);
        $this->assertSame([], $analysis->user_corrections);
        $this->assertSame($this->testUser->id, $analysis->reviewed_by);
    }

    public function test_fields_missing_from_the_request_are_not_corrections(): void
    {
        $item = $this->researchedItem();
        $payload = $this->payload();
        unset($payload['brand'], $payload['upc'], $payload['item_specifics']);

        $this->actingAs($this->testUser)->post(route('intake-queue.publish', $item), $payload)->assertSessionHasNoErrors()->assertRedirect();

        $this->assertSame([], $item->fresh()->aiAnalysis->user_corrections);
    }

    public function test_review_of_an_item_without_an_analysis_row_creates_one(): void
    {
        $item = $this->researchedItem();
        $item->update(['ai_analysis_id' => null]);
        ProductAiAnalysis::query()->delete();

        $this->actingAs($this->testUser)->post(route('intake-queue.publish', $item), $this->payload(['brand' => 'Rheem']))->assertSessionHasNoErrors()->assertRedirect();

        $analysis = $item->fresh()->aiAnalysis;
        $this->assertSame('Protech', $analysis->detected_brand);
        $this->assertEquals(['brand' => ['model' => 'Protech', 'human' => 'Rheem']], $analysis->user_corrections);
    }

    public function test_prices_from_the_extension_alone_are_not_an_ai_answer(): void
    {
        $item = $this->createReadyQueueItem(['enriched_data' => [
            'research_data' => ['market_pricing' => ['ebay_sold_listings' => [['title' => 'Sold one', 'price' => 30]]]],
        ]]);

        $this->actingAs($this->testUser)->post(route('intake-queue.publish', $item), $this->payload())->assertSessionHasNoErrors()->assertRedirect();

        $this->assertNull($item->fresh()->aiAnalysis);
        $this->assertDatabaseMissing('user_activity_logs', ['action' => 'product.intake.ai_reviewed']);
    }

    public function test_reresearch_keeps_the_rejected_answer_and_the_correction(): void
    {
        $item = $this->researchedItem();

        $this->actingAs($this->testUser)->post(route('intake-queue.reresearch', $item), ['brand' => 'Rheem', 'notes' => 'Furnace part']);

        $this->assertArrayNotHasKey('research_data', $item->fresh()->enriched_data);
        $analysis = ProductAiAnalysis::where('queue_item_id', $item->id)->sole();
        $this->assertSame('rejected', $analysis->verification_status);
        $this->assertSame($this->testUser->id, $analysis->reviewed_by);
        $this->assertEquals(['brand' => ['model' => 'Protech', 'human' => 'Rheem']], $analysis->user_corrections);
    }

    public function test_user_of_another_organization_cannot_record_a_review(): void
    {
        $item = $this->researchedItem();
        $organization = Organization::factory()->create();
        $outsider = User::factory()->withPersonalTeam()->create(['organization_id' => $organization->id]);
        OnboardingProgress::create([
            'user_id' => $outsider->id,
            'organization_id' => $organization->id,
            'started_at' => now(),
            'completed_at' => now(),
            'current_step' => 'completed',
            'steps_completed' => [],
        ]);

        foreach (['intake-queue.publish', 'intake-queue.publish-with-ebay', 'intake-queue.reresearch'] as $route) {
            $this->assertGreaterThanOrEqual(400, $this->actingAs($outsider)->postJson(route($route, $item), $this->payload(['name' => 'Theirs']))->status());
        }

        $analysis = $item->fresh()->aiAnalysis;
        $this->assertNull($analysis->reviewed_by);
        $this->assertNull($analysis->user_corrections);
    }
}
