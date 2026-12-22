<?php

namespace App\Services\AI;

/**
 * Cleans decoded JSON written by a model that had no search tool.
 */
class ModelOutput
{
    /**
     * Fields only code may set, from real API results.
     */
    protected const SOURCE_KEYS = [
        'market_pricing',
        'price_range',
        'ebay_sold_listings',
        'ebay_active_listings',
        'images',
        'source_links',
        'identification_sources',
        'technical_documentation_links',
        'data_sources',
    ];

    protected const URL_PATTERN = '~(?:https?://|www\.)\S+|\b(?:[a-z0-9-]+\.)+(?:com|net|org|info|io|gov|edu|co\.uk|ca|de)/\S*~i';

    /**
     * Drop listings, prices, images and links the model claims to have found,
     * and remove any URL left inside its text.
     */
    public static function withoutSources(array $data): array
    {
        $clean = [];

        foreach ($data as $key => $value) {
            if (in_array($key, self::SOURCE_KEYS, true)) {
                continue;
            }

            if (is_array($value)) {
                $value = self::withoutSources($value);
            } elseif (is_string($value) && preg_match(self::URL_PATTERN, $value)) {
                $value = trim(preg_replace('/ {2,}/', ' ', preg_replace(self::URL_PATTERN, '', $value)));
            }

            $clean[$key] = $value;
        }

        return $clean;
    }
}
