<?php

namespace Tests\Feature\IntakeQueue;

use App\Models\Catalog\ProductIntakeQueue;
use App\Services\AI\IdentificationEvaluator;
use App\Services\ProductIdentificationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class IdentificationEvaluationTest extends TestCase
{
    use RefreshDatabase;

    private const EXPECTED = ['identified' => true, 'manufacturer' => ['Protech', 'Rheem'], 'part_number' => '62-24164-01', 'product' => ['ignition']];

    /** @var string[] */
    private array $files = [];

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        config(['services.gemini_eval.key' => null]);
    }

    protected function tearDown(): void
    {
        array_map('unlink', array_filter($this->files, 'is_file'));
        parent::tearDown();
    }

    private function answer(array $product = [], string $confidence = 'high', bool $identified = true): array
    {
        return ['identification_results' => [
            'product_identified' => $identified,
            'identification_confidence' => $confidence,
            'most_likely_product' => array_merge([
                'complete_part_number' => '62-24164-01',
                'product_name' => 'Direct Spark Ignition control',
                'manufacturer' => 'Rheem',
                'product_type' => 'Furnace part',
            ], $product),
            'reasoning' => 'Listing title',
        ]];
    }

    private function tempFile(?array $content = null): string
    {
        $this->files[] = $path = tempnam(sys_get_temp_dir(), 'eval');
        if ($content !== null) {
            file_put_contents($path, json_encode($content));
        }

        return $path;
    }

    private function caseFile(array $answer): string
    {
        return $this->tempFile(['cases' => [[
            'id' => 'ignition',
            'item' => ['brand' => 'Protech', 'manufacturer_part_number' => '62-24164-01', 'product_category' => 'hvac_refrigeration'],
            'evidence' => ['Protech 62-24164-01 Direct Spark Ignition'],
            'expected' => self::EXPECTED,
            'label_confirmed' => false,
            'answer' => $answer,
        ]]]);
    }

    public function test_scorer_ignores_case_and_punctuation_and_accepts_any_listed_manufacturer(): void
    {
        $score = (new IdentificationEvaluator)->score(self::EXPECTED, $this->answer(['manufacturer' => 'RHEEM', 'complete_part_number' => '6224164 01']));

        $this->assertSame(['manufacturer' => true, 'part_number' => true, 'product' => true], $score['fields']);
        $this->assertFalse($score['confident_wrong']);
    }

    public function test_wrong_answer_counts_as_confident_only_at_levels_that_can_pass_review(): void
    {
        $wrong = ['product_name' => 'PC power supply', 'product_type' => 'Computer part'];
        $evaluator = new IdentificationEvaluator;

        foreach (['high' => true, 'medium' => true, 'low' => false, 'none' => false] as $level => $confident) {
            $score = $evaluator->score(self::EXPECTED, $this->answer($wrong, $level));
            $this->assertFalse($score['fields']['product']);
            $this->assertSame($confident, $score['confident_wrong'], $level);
        }
    }

    public function test_identifying_an_unknowable_item_is_wrong_and_declining_is_not(): void
    {
        $evaluator = new IdentificationEvaluator;

        $this->assertTrue($evaluator->score(['identified' => false], $this->answer())['confident_wrong']);
        $this->assertFalse($evaluator->score(['identified' => false], $this->answer([], 'none', false))['confident_wrong']);
    }

    public function test_summary_counts_unusable_answers_as_not_identified_and_not_correct(): void
    {
        $evaluator = new IdentificationEvaluator;
        $metrics = $evaluator->summarize([
            'good' => $evaluator->score(self::EXPECTED, $this->answer()),
            'unusable' => $evaluator->score(self::EXPECTED, null),
            'unknowable' => $evaluator->score(['identified' => false], $this->answer([], 'none', false)),
        ]);

        $this->assertSame([
            'manufacturer correct' => [1, 2],
            'part_number correct' => [1, 2],
            'product correct' => [1, 2],
            'not identified' => [2, 3],
            'confident and wrong' => [0, 3],
        ], $metrics);
    }

    public function test_offline_run_scores_the_shipped_cases_without_any_request(): void
    {
        $save = $this->tempFile();

        $this->artisan('intake:evaluate', ['--save' => $save])
            ->expectsOutputToContain('test the scorer, not the model')
            ->assertSuccessful();

        Http::assertNothingSent();
        $run = json_decode(file_get_contents($save), true);
        $this->assertSame('stored', $run['answers_from']);
        $this->assertSame([1, 4], $run['metrics']['confident and wrong']);
        $this->assertSame([1, 4], $run['metrics']['not identified']);
        $this->assertSame([2, 3], $run['metrics']['product correct']);
        $this->assertDatabaseCount('product_intake_queue', 0);
    }

    public function test_compare_shows_the_earlier_run_next_to_this_one(): void
    {
        $earlier = $this->tempFile();
        $wrong = $this->answer(['product_name' => 'PC power supply', 'product_type' => 'Computer part']);
        $this->assertSame(0, Artisan::call('intake:evaluate', ['--cases' => $this->caseFile($wrong), '--save' => $earlier]));

        $this->assertSame(0, Artisan::call('intake:evaluate', ['--cases' => $this->caseFile($this->answer()), '--compare' => $earlier]));

        $this->assertMatchesRegularExpression('/product correct\s*\|\s*0\/1 \(0%\)\s*\|\s*1\/1 \(100%\)/', Artisan::output());
    }

    public function test_stored_answer_that_breaks_the_schema_is_reported_and_scored_as_unusable(): void
    {
        $this->artisan('intake:evaluate', ['--cases' => $this->caseFile(['identification_results' => ['product_identified' => 'maybe']])])
            ->expectsOutputToContain('no usable answer')
            ->assertSuccessful();
    }

    public function test_live_run_is_refused_without_the_evaluation_key(): void
    {
        $this->artisan('intake:evaluate', ['--live' => true])
            ->expectsOutputToContain('GEMINI_EVAL_API_KEY is not set')
            ->assertFailed();

        Http::assertNothingSent();
    }

    public function test_live_run_sends_the_evaluation_key_and_the_prompt_it_reports(): void
    {
        config(['services.gemini_eval.key' => 'eval-key']);
        Http::fake(['generativelanguage.googleapis.com/*' => Http::response(
            ['candidates' => [['content' => ['parts' => [['text' => json_encode($this->answer())]]]]]]
        )]);

        $this->artisan('intake:evaluate', ['--live' => true, '--cases' => $this->caseFile([])])->assertSuccessful();

        $item = (new ProductIntakeQueue)->forceFill(['brand' => 'Protech', 'manufacturer_part_number' => '62-24164-01', 'product_category' => 'hvac_refrigeration']);
        $prompt = app(ProductIdentificationService::class)->prompt($item, ['Protech 62-24164-01 Direct Spark Ignition']);
        Http::assertSentCount(1);
        Http::assertSent(fn (Request $r) => $r->hasHeader('x-goog-api-key', 'eval-key')
            && $r['contents'][0]['parts'][0]['text'] === $prompt);
    }
}
