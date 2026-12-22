<?php

namespace App\Services\AI;

/**
 * Gemini `responseSchema` definitions for the intake calls. The API constrains the
 * answer to them and ModelOutput::decode() checks the answer again on our side.
 *
 * The format has no free-form maps, so specifications travel as name/value lists.
 */
class ResponseSchema
{
    public static function identification(): array
    {
        return self::object([
            'identification_results' => self::object([
                'product_identified' => ['type' => 'BOOLEAN'],
                'identification_confidence' => self::enum(['high', 'medium', 'low', 'none']),
                'user_type_validation' => self::object([
                    'user_expected_type' => self::string(),
                    'ai_determined_type' => self::string(),
                    'type_classification_matches' => ['type' => 'BOOLEAN'],
                    'type_confidence' => self::enum(['high', 'medium', 'low']),
                    'type_reasoning' => self::string(),
                ]),
                'most_likely_product' => self::object([
                    'complete_part_number' => self::string(),
                    'product_name' => self::string(),
                    'manufacturer' => self::string(),
                    'product_type' => self::string(),
                ]),
                'reasoning' => self::string(),
            ], ['product_identified', 'identification_confidence', 'most_likely_product', 'reasoning']),
            'search_strategy_for_stage2' => self::object([
                'primary_search_terms' => self::list(self::string()),
                'secondary_search_terms' => self::list(self::string()),
                'recommended_approach' => self::string(),
            ]),
        ], ['identification_results']);
    }

    public static function enrichment(): array
    {
        return self::object([
            'product_identity' => self::object([
                'brand' => self::string(),
                'model' => self::string(),
                'manufacturer_part_number' => self::string(),
                'verified_complete_part_number' => self::string(),
                'upc' => self::string(),
                'ean' => self::string(),
                'title' => self::string(),
                'category' => self::string(),
                'subcategory' => self::string(),
            ], ['brand', 'model', 'title']),
            'product_details' => self::object([
                'condition' => self::string(),
                'description' => self::string(),
                'key_features' => self::list(self::string()),
                'specifications' => self::pairs(),
                'weight' => self::string(),
                'dimensions' => self::string(),
                'package_contents' => self::list(self::string()),
                'warranty' => self::string(),
            ], ['description']),
            'listing_optimization' => self::object([
                'suggested_title' => self::string(),
                'primary_keywords' => self::list(self::string()),
                'secondary_keywords' => self::list(self::string()),
                'bullet_points' => self::list(self::string()),
                'description_template' => self::string(),
                'platform_specific_tips' => self::object([
                    'ebay' => self::object([
                        'best_listing_format' => self::string(),
                        'item_specifics' => self::pairs(),
                    ]),
                ]),
            ], ['suggested_title']),
            'component_breakdown' => self::list(self::object([
                'name' => self::string(),
                'part_number' => self::string(),
                'manufacturer' => self::string(),
                'quantity' => ['type' => 'INTEGER'],
                'category' => self::string(),
                'specs' => self::pairs(),
            ], ['name'])),
        ], ['product_identity', 'product_details', 'listing_optimization']);
    }

    protected static function object(array $properties, array $required = []): array
    {
        return ['type' => 'OBJECT', 'properties' => $properties] + ($required ? ['required' => $required] : []);
    }

    protected static function list(array $items): array
    {
        return ['type' => 'ARRAY', 'items' => $items];
    }

    protected static function pairs(): array
    {
        return self::list(self::object(['name' => self::string(), 'value' => self::string()], ['name', 'value']));
    }

    protected static function string(): array
    {
        return ['type' => 'STRING'];
    }

    protected static function enum(array $values): array
    {
        return ['type' => 'STRING', 'enum' => $values];
    }
}
