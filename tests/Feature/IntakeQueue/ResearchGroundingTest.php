<?php

namespace Tests\Feature\IntakeQueue;

use App\Models\AI\AiCategoryPrompt;
use App\Models\Catalog\ProductIntakeQueue;
use App\Models\Integration\IntegrationCredential;
use App\Services\AI\PromptService;
use App\Services\EbayBrowseService;
use App\Services\EbaySearchResult;
use App\Services\ProductIdentificationService;
use App\Services\ProductResearchOrchestrator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;
use Tests\Traits\CreatesIntakeQueueItems;

/**
 * Gemini is called with no search tool, so any listing, price or link it writes is invented.
 * Listings may only come from the eBay API.
 */
class ResearchGroundingTest extends TestCase
{
    use CreatesIntakeQueueItems;
    use RefreshDatabase;

    private const REAL_LISTING = [
        'title' => 'NCR 7167 POS Terminal',
        'price' => 120.00,
        'link' => 'https://www.ebay.com/itm/111111111111',
        'image' => 'https://i.ebayimg.com/real.jpg',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        $this->setUpIntakeQueueTestFixtures();

        IntegrationCredential::create([
            'organization_id' => $this->testOrganization->id,
            'team_id' => $this->testTeam->id,
            'platform' => 'gemini',
            'environment' => 'production',
            'name' => 'Gemini Test',
            'client_id' => 'test',
            'client_secret' => 'test-key',
            'is_active' => true,
        ]);
    }

    public static function confidenceLevels(): array
    {
        return [
            'high' => ['high', true],
            'medium' => ['medium', true],
            'low' => ['low', false],
            'none' => ['none', false],
        ];
    }

    #[DataProvider('confidenceLevels')]
    public function test_without_ebay_listings_research_returns_manual_template(string $confidence, bool $identified): void
    {
        $this->fakeGemini($confidence, $identified);
        $this->fakeEbay([]);

        $result = $this->research($this->makeItem());

        $this->assertTrue($result['manual_research_needed']);
        $this->assertSame('enhanced_template', $result['data_source']);
        $this->assertSame([], $result['market_pricing']['ebay_sold_listings']);
        $this->assertSame([], $result['market_pricing']['ebay_active_listings']);
        $this->assertSame(0, $result['market_pricing']['recommended_list_price']);
        $this->assertNoModelSources($result);
        Http::assertNotSent(fn (Request $r) => (bool) preg_match('/search the web|web research/i', $r->body()));
    }

    #[DataProvider('identifiedConfidenceLevels')]
    public function test_with_ebay_listings_only_api_data_reaches_the_result(string $confidence): void
    {
        $this->fakeGemini($confidence, true);
        $this->fakeEbay([self::REAL_LISTING]);

        $result = $this->research($this->makeItem());

        $this->assertSame('stage2_ebay_enrichment', $result['data_source']);
        $this->assertSame([], $result['market_pricing']['ebay_sold_listings']);
        $this->assertSame([self::REAL_LISTING], $result['market_pricing']['ebay_active_listings']);
        $this->assertSame(120.0, $result['market_pricing']['recommended_list_price']);
        $this->assertArrayNotHasKey('other_sources', $result['market_pricing']);
        $this->assertSame([self::REAL_LISTING['image']], $result['images']);
        $this->assertSame('Thermal receipt printer, see for details', $result['product_details']['description']);
        $this->assertNoModelSources($result);
    }

    public static function identifiedConfidenceLevels(): array
    {
        return ['high' => ['high'], 'medium' => ['medium']];
    }

    public function test_identification_is_cached_for_a_day(): void
    {
        $this->fakeGemini('high', true);
        $item = $this->makeItem();
        $service = app(ProductIdentificationService::class)->forOrganization($this->testOrganization->id);

        $service->identify($item);
        $this->travel(23)->hours();
        $service->identify($item);
        Http::assertSentCount(1);

        $this->travel(2)->hours();
        $service->identify($item);
        Http::assertSentCount(2);
    }

    private function research(ProductIntakeQueue $item): array
    {
        return app(ProductResearchOrchestrator::class)->researchWithTwoStageProcess($item);
    }

    private function makeItem(): ProductIntakeQueue
    {
        return $this->createPendingQueueItem([
            'brand' => 'NCR',
            'manufacturer_part_number' => '7167',
            'barcode' => null,
        ]);
    }

    private function fakeEbay(array $listings): void
    {
        $this->mock(EbayBrowseService::class, function ($mock) use ($listings) {
            $mock->shouldReceive('isAvailable')->andReturn(true);
            $mock->shouldReceive('search')->andReturn(new EbaySearchResult([], $listings));
        });
    }

    /**
     * Every Gemini call answers with a valid result padded with invented sources.
     */
    private function fakeGemini(string $confidence, bool $identified): void
    {
        $invented = [
            'title' => 'Invented sale',
            'price' => 999,
            'link' => 'https://www.ebay.com/itm/999999999999',
        ];

        $answer = [
            'identification_results' => [
                'product_identified' => $identified,
                'identification_confidence' => $confidence,
                'most_likely_product' => [
                    'product_name' => 'NCR 7167',
                    'complete_part_number' => '7167',
                    'manufacturer' => 'NCR',
                ],
                'reasoning' => 'Listed at https://invented.example/spec',
            ],
            'source_links' => [['type' => 'datasheet', 'url' => 'https://invented.example/a.pdf', 'description' => 'Datasheet']],
            'product_identity' => ['brand' => 'NCR', 'model' => '7167', 'title' => 'NCR 7167'],
            'product_details' => [
                'description' => 'Thermal receipt printer, see www.invented.example/7167 for details',
                'technical_documentation_links' => ['invented.com/manual.pdf'],
            ],
            'listing_optimization' => ['suggested_title' => 'NCR 7167 Receipt Printer'],
            'market_pricing' => [
                'ebay_sold_listings' => [$invented],
                'ebay_active_listings' => [$invented],
                'other_sources' => [$invented],
                'recommended_list_price' => 999,
            ],
            'images' => ['https://invented.example/photo.jpg'],
            'competitive_analysis' => ['similar_products' => [['product_name' => 'NCR 7168', 'price_range' => '$777 - $888']]],
        ];

        Http::fake(['generativelanguage.googleapis.com/*' => Http::response([
            'candidates' => [['content' => ['parts' => [['text' => json_encode($answer)]]]]],
        ])]);
    }

    private function assertNoModelSources(array $result): void
    {
        $json = json_encode($result, JSON_UNESCAPED_SLASHES);

        $this->assertStringNotContainsString('invented.', $json);
        $this->assertStringNotContainsString('Invented sale', $json);
        $this->assertStringNotContainsString('999999999999', $json);
        $this->assertStringNotContainsString('$777', $json);
        $this->assertStringNotContainsString('source_links', $json);
    }

    public static function promptSources(): array
    {
        return [
            'enterprise IT template' => ['network_equipment', null],
            'industrial template' => ['industrial_equipment', null],
            'generic template' => ['hvac_refrigeration', null],
            'database prompt' => ['hvac_refrigeration', 'Always name the exact product for {brand}.'],
        ];
    }

    /** A prompt edited in admin must not be able to drop the "say unknown" rule. */
    #[DataProvider('promptSources')]
    public function test_every_identification_prompt_ends_with_the_grounding_rules(string $category, ?string $databasePrompt): void
    {
        if ($databasePrompt !== null) {
            AiCategoryPrompt::create([
                'organization_id' => $this->testOrganization->id,
                'category_slug' => 'advanced_general_product',
                'prompt_type' => 'stage1_identification',
                'name' => 'Custom',
                'prompt_content' => $databasePrompt,
                'is_active' => true,
            ]);
        }
        Http::fake(['generativelanguage.googleapis.com/*' => Http::response([], 500)]);

        app(ProductIdentificationService::class)
            ->forOrganization($this->testOrganization->id)
            ->identify($this->createPendingQueueItem(['product_category' => $category, 'brand' => 'Acme']), [self::REAL_LISTING]);

        Http::assertSent(function (Request $request) use ($databasePrompt) {
            $prompt = $request['contents'][0]['parts'][0]['text'];

            return str_ends_with($prompt, PromptService::GROUNDING_RULES)
                && substr_count($prompt, 'ANTI-HALLUCINATION') === 1
                && str_contains($prompt, self::REAL_LISTING['title'])
                && ($databasePrompt === null || str_contains($prompt, 'Always name the exact product for Acme.'));
        });
    }

    public function test_admin_prompt_test_sends_the_same_grounding_rules(): void
    {
        Http::fake(['generativelanguage.googleapis.com/*' => Http::response(['candidates' => []])]);

        $result = app(PromptService::class)->testPromptWithApi('Identify {brand}', ['brand' => 'Acme'], $this->testOrganization->id);

        $this->assertTrue($result['success']);
        $this->assertStringEndsWith(PromptService::GROUNDING_RULES, $result['rendered_prompt']);
        Http::assertSent(fn (Request $request) => $request['contents'][0]['parts'][0]['text'] === $result['rendered_prompt']);
    }
}
