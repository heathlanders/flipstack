<?php

namespace Tests\Feature\IntakeQueue;

use App\Models\Integration\IntegrationCredential;
use App\Services\GeminiProductResearch;
use App\Services\ProductIdentificationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;
use Tests\Traits\CreatesIntakeQueueItems;

/**
 * Gemini calls ask for schema-bound JSON, and an answer that breaks the schema is a
 * handled failure rather than half-filled product data.
 */
class StructuredOutputTest extends TestCase
{
    use CreatesIntakeQueueItems;
    use RefreshDatabase;

    private const IDENTIFICATION = [
        'identification_results' => [
            'product_identified' => true,
            'identification_confidence' => 'high',
            'most_likely_product' => [
                'complete_part_number' => '7167',
                'product_name' => 'NCR 7167',
                'manufacturer' => 'NCR',
                'product_type' => 'Receipt printer',
            ],
            'reasoning' => 'Matches the listings',
        ],
        'search_strategy_for_stage2' => ['primary_search_terms' => ['NCR', '7167']],
    ];

    private const ENRICHMENT = [
        'product_identity' => ['brand' => 'NCR', 'model' => '7167', 'title' => 'NCR 7167'],
        'product_details' => [
            'description' => 'Thermal receipt printer',
            'key_features' => ['Two-sided printing'],
            'specifications' => [
                ['name' => 'Interface', 'value' => 'USB'],
                ['name' => '', 'value' => 'dropped'],
            ],
        ],
        'listing_optimization' => [
            'suggested_title' => 'NCR 7167 Receipt Printer',
            'primary_keywords' => ['NCR'],
            'bullet_points' => ['USB'],
            'platform_specific_tips' => ['ebay' => ['item_specifics' => [['name' => 'Brand', 'value' => 'NCR']]]],
        ],
        'component_breakdown' => [
            ['name' => 'Power supply', 'quantity' => 1, 'category' => 'PSU', 'specs' => [['name' => 'watts', 'value' => '75']]],
        ],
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

    public function test_both_calls_request_json_bound_to_a_schema(): void
    {
        $this->fakeAnswer(self::IDENTIFICATION);
        $this->assertNotNull($this->identify());
        $this->assertSchemaSent('identification_results');

        Http::swap(new \Illuminate\Http\Client\Factory);
        $this->fakeAnswer(self::ENRICHMENT);
        $this->assertNotNull($this->enrich());
        $this->assertSchemaSent('listing_optimization');
    }

    public static function badIdentifications(): array
    {
        $without = function (string $path) {
            $data = self::IDENTIFICATION;
            data_forget($data, $path);

            return json_encode($data);
        };
        $with = function (string $path, mixed $value) {
            $data = self::IDENTIFICATION;
            data_set($data, $path, $value);

            return json_encode($data);
        };

        return [
            'missing identified flag' => [$without('identification_results.product_identified')],
            'missing confidence' => [$without('identification_results.identification_confidence')],
            'missing product' => [$without('identification_results.most_likely_product')],
            'unknown confidence value' => [$with('identification_results.identification_confidence', 'very sure')],
            'flag is a string' => [$with('identification_results.product_identified', 'yes')],
            'list instead of object' => ['[]'],
            'scalar' => ['"ok"'],
            'truncated json' => ['{"identification_results": {"product_identified": tr'],
        ];
    }

    #[DataProvider('badIdentifications')]
    public function test_bad_identification_is_a_handled_failure(string $body): void
    {
        $this->fakeAnswer($body);

        $this->assertNull($this->identify());
    }

    public static function badEnrichments(): array
    {
        $answer = self::ENRICHMENT;
        unset($answer['product_details']);
        $wrongType = self::ENRICHMENT;
        $wrongType['listing_optimization']['suggested_title'] = ['a', 'b'];

        return [
            'missing details' => [json_encode($answer)],
            'title is a list' => [json_encode($wrongType)],
            'scalar' => ['null'],
        ];
    }

    #[DataProvider('badEnrichments')]
    public function test_bad_enrichment_is_a_handled_failure(string $body): void
    {
        $this->fakeAnswer($body);

        $this->assertNull($this->enrich());
    }

    public function test_name_value_lists_become_the_maps_the_app_reads(): void
    {
        $this->fakeAnswer(self::ENRICHMENT);

        $result = $this->enrich();

        $this->assertSame(['Interface' => 'USB'], $result['product_details']['specifications']);
        $this->assertSame(['Brand' => 'NCR'], $result['listing_optimization']['platform_specific_tips']['ebay']['item_specifics']);
        $this->assertSame(['watts' => '75'], $result['component_breakdown'][0]['specs']);
    }

    private function identify(): ?array
    {
        return app(ProductIdentificationService::class)
            ->forOrganization($this->testOrganization->id)
            ->identify($this->createPendingQueueItem(['brand' => 'NCR', 'manufacturer_part_number' => '7167']));
    }

    private function enrich(): ?array
    {
        return app(GeminiProductResearch::class)
            ->forOrganization($this->testOrganization->id)
            ->enrichWithEbayDataAndIdentification(self::IDENTIFICATION, ['manufacturer_part_number' => '7167'], [
                'sold_listings' => [],
                'active_listings' => [['title' => 'NCR 7167', 'price' => 120.0]],
            ], 'complete_unit', 'NCR');
    }

    private function fakeAnswer(array|string $answer): void
    {
        Http::fake(['generativelanguage.googleapis.com/*' => Http::response([
            'candidates' => [['content' => ['parts' => [['text' => is_string($answer) ? $answer : json_encode($answer)]]]]],
        ])]);
    }

    private function assertSchemaSent(string $property): void
    {
        Http::assertSent(fn (Request $r) => $r['generationConfig']['responseMimeType'] === 'application/json'
            && isset($r['generationConfig']['responseSchema']['properties'][$property]));
    }
}
