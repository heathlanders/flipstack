<?php

namespace App\Services\Catalog;

use App\Models\Catalog\ProductAiAnalysis;
use App\Models\Catalog\ProductIntakeQueue;
use App\Models\User\User;
use App\Models\User\UserActivityLog;

/**
 * Records who reviewed an AI identification and which of its values they changed.
 * Callers authorize the item first; the analysis row has no organization of its own
 * and is scoped through its queue item.
 */
class IntakeReviewRecorder
{
    /**
     * @param  array<string,mixed>  $human  Values the reviewer submitted, keyed like modelValues()
     */
    public function record(ProductIntakeQueue $item, User $reviewer, array $human, string $source, bool $rejected = false): void
    {
        $model = $this->modelValues($item);
        if ($model === []) {
            return;
        }

        $analysis = $item->aiAnalysis ?? $this->createAnalysis($item, $model);
        $corrections = $analysis->user_corrections ?? [];

        foreach ($this->flatten($human) as $field => $value) {
            [$name] = explode('.', $field, 2);
            if (! array_key_exists($name, $model)) {
                continue;
            }

            $modelValue = $name === $field ? $model[$name] : $this->specific($model[$name], substr($field, strlen($name) + 1));
            if ($this->normalize($name, $modelValue) === $this->normalize($name, $value)) {
                unset($corrections[$field]);
            } else {
                $corrections[$field] = ['model' => $modelValue, 'human' => $value];
            }
        }

        $status = $rejected ? 'rejected' : ($corrections === [] ? 'verified' : 'corrected');
        $analysis->update([
            'user_corrections' => $corrections,
            'verification_status' => $status,
            'reviewed_by' => $reviewer->id,
            'reviewed_at' => now(),
        ]);

        UserActivityLog::log(
            'product.intake.ai_reviewed',
            "Reviewed the AI identification of intake item #{$item->id}",
            $reviewer,
            [
                'queue_id' => $item->id,
                'analysis_id' => $analysis->id,
                'status' => $status,
                'corrected_fields' => array_keys($corrections),
                'source' => $source,
            ],
            'info',
            'product',
        );
    }

    /**
     * What the pipeline suggested, before anyone edited it. Read from research
     * directly: the merged fields already prefer what the user typed at capture.
     *
     * @return array<string,mixed>
     */
    protected function modelValues(ProductIntakeQueue $item): array
    {
        $enriched = $item->enriched_data ?? [];
        $research = $this->research($item);
        // Same sources and order as the review wizard
        $specifics = array_merge(
            $research['product_details']['specifications'] ?? [],
            $research['listing_optimization']['platform_specific_tips']['ebay']['item_specifics'] ?? [],
            $enriched['merged_product_fields']['listing_optimization']['platform_specific_tips']['ebay']['item_specifics'] ?? [],
        );

        if ($research === []) {
            return [];
        }

        $identity = $research['product_identity'];

        return [
            'title' => $identity['title'] ?? null,
            'brand' => $identity['brand'] ?? null,
            'model' => $identity['model'] ?? null,
            'mpn' => $identity['mpn'] ?? $identity['manufacturer_part_number'] ?? null,
            'upc' => $identity['upc'] ?? null,
            'price' => $research['market_pricing']['recommended_list_price'] ?? null,
            'item_specifics' => $specifics,
        ];
    }

    /**
     * The research answer, or empty when nothing identified the item. The browser extension
     * stores sold prices under research_data too, so prices alone are not an AI answer.
     *
     * @return array<string,mixed>
     */
    protected function research(ProductIntakeQueue $item): array
    {
        $research = $item->enriched_data['research_data'] ?? [];

        return array_filter($research['product_identity'] ?? []) !== [] ? $research : [];
    }

    /**
     * The pipeline leaves no analysis row when saving it failed.
     */
    protected function createAnalysis(ProductIntakeQueue $item, array $model): ProductAiAnalysis
    {
        $research = $this->research($item);

        $analysis = ProductAiAnalysis::create([
            'queue_item_id' => $item->id,
            'product_id' => $item->product_id,
            'analysis_type' => $research['data_source'] ?? 'enhanced_research',
            'detected_brand' => $model['brand'],
            'detected_model' => $model['model'],
            'confidence_score' => $item->ai_confidence_score,
            'raw_response' => $research,
        ]);
        $item->update(['ai_analysis_id' => $analysis->id]);
        $item->setRelation('aiAnalysis', $analysis);

        return $analysis;
    }

    /** @return array<string,mixed> item specifics become "item_specifics.Name" */
    protected function flatten(array $human): array
    {
        foreach ($human['item_specifics'] ?? [] as $name => $value) {
            $human["item_specifics.{$name}"] = $value;
        }
        unset($human['item_specifics']);

        return $human;
    }

    protected function specific(array $specifics, string $name): mixed
    {
        return array_change_key_case($specifics)[strtolower($name)] ?? null;
    }

    /**
     * Case, spacing and number format are not corrections.
     */
    protected function normalize(string $field, mixed $value): string
    {
        if (is_array($value)) {
            $value = implode(', ', $value);
        }

        return match ($field) {
            'price' => (string) round((float) $value, 2),
            'upc' => (string) preg_replace('/\D/', '', (string) $value),
            default => mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', (string) $value))),
        };
    }
}
