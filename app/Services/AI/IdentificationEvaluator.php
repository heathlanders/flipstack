<?php

namespace App\Services\AI;

/**
 * Scores identification answers against labelled items.
 */
class IdentificationEvaluator
{
    /** Levels that can lift an item out of needs_review, see ProcessQueueItem. */
    protected const CONFIDENT = ['high', 'medium'];

    /**
     * @param  array  $expected  Label from the case file
     * @param  array|null  $answer  Decoded model answer, null when it was unusable
     * @return array{identified: bool, confidence: ?string, fields: array<string,bool>, confident_wrong: bool}
     */
    public function score(array $expected, ?array $answer): array
    {
        $result = $answer['identification_results'] ?? [];
        $product = $result['most_likely_product'] ?? [];
        $identified = $result['product_identified'] ?? false;
        $confidence = $result['identification_confidence'] ?? null;

        $fields = [];
        if ($expected['identified']) {
            $kind = mb_strtolower(($product['product_name'] ?? '').' '.($product['product_type'] ?? ''));
            $fields = [
                'manufacturer' => $identified && in_array(
                    $this->plain($product['manufacturer'] ?? ''), array_map($this->plain(...), $expected['manufacturer']), true
                ),
                'part_number' => $identified && $this->plain($product['complete_part_number'] ?? '') === $this->plain($expected['part_number']),
                'product' => $identified && collect($expected['product'])->contains(fn (string $word) => str_contains($kind, mb_strtolower($word))),
            ];
        }

        $wrong = $identified && (! $expected['identified'] || in_array(false, $fields, true));

        return [
            'identified' => $identified,
            'confidence' => $confidence,
            'fields' => $fields,
            'confident_wrong' => $wrong && in_array($confidence, self::CONFIDENT, true),
        ];
    }

    /**
     * @param  array<string,array>  $scores  Results of score(), keyed by case id
     * @return array<string,array{0: int, 1: int}> metric => [count, out of]
     */
    public function summarize(array $scores): array
    {
        $scores = collect($scores);
        $total = $scores->count();
        $metrics = [];

        foreach (['manufacturer', 'part_number', 'product'] as $field) {
            $labelled = $scores->pluck('fields')->filter(fn (array $fields) => isset($fields[$field]));
            $metrics["{$field} correct"] = [$labelled->where($field, true)->count(), $labelled->count()];
        }

        return $metrics + [
            'not identified' => [$scores->where('identified', false)->count(), $total],
            'confident and wrong' => [$scores->where('confident_wrong', true)->count(), $total],
        ];
    }

    protected function plain(string $value): string
    {
        return (string) preg_replace('/[^a-z0-9]/', '', mb_strtolower($value));
    }
}
