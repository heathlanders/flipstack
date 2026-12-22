<?php

namespace App\Console\Commands;

use App\Models\Catalog\ProductIntakeQueue;
use App\Services\AI\IdentificationEvaluator;
use App\Services\AI\ModelOutput;
use App\Services\AI\ResponseSchema;
use App\Services\ProductIdentificationService;
use Illuminate\Console\Command;

/**
 * Runs identification over a fixed set of labelled items. Reads stored answers by
 * default; --live calls Gemini with a key set aside for evaluation, never with an
 * organization's key.
 */
class EvaluateIdentification extends Command
{
    protected $signature = 'intake:evaluate
        {--cases= : Case file, default resources/evaluation/identification-cases.json}
        {--live : Ask Gemini instead of reading stored answers; costs money, needs GEMINI_EVAL_API_KEY}
        {--save= : Write metrics and answers to this JSON file}
        {--compare= : Show the metrics of an earlier --save file next to this run}';

    protected $description = 'Measure product identification against labelled items';

    public function handle(ProductIdentificationService $service, IdentificationEvaluator $evaluator): int
    {
        $live = (bool) $this->option('live');
        if ($live) {
            $key = config('services.gemini_eval.key');
            if (! $key) {
                $this->error('GEMINI_EVAL_API_KEY is not set. Live runs never use an organization\'s key.');

                return self::FAILURE;
            }
            $service->withApiKey($key);
        }

        $cases = $this->readJson($this->option('cases') ?: resource_path('evaluation/identification-cases.json'))['cases'];
        $scores = $answers = $prompts = $rows = [];

        foreach ($cases as $i => $case) {
            // Never saved. The id only keeps the identification cache apart per case and run.
            $item = (new ProductIntakeQueue)->forceFill($case['item'] + ['id' => -1 - $i, 'updated_at' => now()]);
            $prompts[] = $service->prompt($item, $case['evidence']);

            $answers[$case['id']] = $answer = $live ? $service->identify($item, $case['evidence']) : $this->stored($case);
            $scores[$case['id']] = $score = $evaluator->score($case['expected'], $answer);

            $rows[] = [
                $case['id'],
                $score['identified'] ? 'yes' : 'no',
                $score['confidence'] ?? 'no usable answer',
                implode(', ', array_keys($score['fields'], false, true)) ?: '-',
                $score['confident_wrong'] ? 'YES' : '-',
                $case['label_confirmed'] ? 'yes' : 'no',
            ];
        }

        $run = [
            'prompt_version' => substr(hash('sha256', implode("\n", $prompts)), 0, 12),
            'answers_from' => $live ? 'live' : 'stored',
            'metrics' => $evaluator->summarize($scores),
            'answers' => $answers,
        ];

        $this->table(['Case', 'Identified', 'Confidence', 'Wrong fields', 'Confident and wrong', 'Label confirmed'], $rows);
        $this->report($run, $this->option('compare') ? $this->readJson($this->option('compare')) : null);

        if (! $live && collect($cases)->contains(fn (array $case) => ($case['answer']['source'] ?? null) === 'reconstructed')) {
            $this->warn('Some stored answers are reconstructed by hand. These numbers test the scorer, not the model.');
        }

        if ($path = $this->option('save')) {
            file_put_contents($path, json_encode($run, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
            $this->info("Saved to {$path}");
        }

        return self::SUCCESS;
    }

    /** A stored answer goes through the same schema check as a live one. */
    protected function stored(array $case): ?array
    {
        try {
            return ModelOutput::decode(json_encode($case['answer']), ResponseSchema::identification());
        } catch (\UnexpectedValueException $e) {
            $this->warn("{$case['id']}: {$e->getMessage()}");

            return null;
        }
    }

    protected function report(array $run, ?array $earlier): void
    {
        $show = fn (?array $m) => $m === null ? '-' : "{$m[0]}/{$m[1]}".($m[1] ? ' ('.round(100 * $m[0] / $m[1]).'%)' : '');
        $label = fn (array $r) => "{$r['answers_from']}, prompt {$r['prompt_version']}";

        $rows = [];
        foreach ($run['metrics'] as $name => $metric) {
            $rows[] = $earlier ? [$name, $show($earlier['metrics'][$name] ?? null), $show($metric)] : [$name, $show($metric)];
        }

        $this->table($earlier ? ['Metric', 'Earlier: '.$label($earlier), 'Now: '.$label($run)] : ['Metric', $label($run)], $rows);
    }

    protected function readJson(string $path): array
    {
        return json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
    }
}
