<?php

namespace App\Services\AI;

/**
 * Decodes and cleans JSON written by a model that had no search tool.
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
     * Decode a model answer and check it against the schema it was asked for.
     *
     * @throws \UnexpectedValueException when the answer is not usable
     */
    public static function decode(?string $text, array $schema): array
    {
        $data = json_decode(trim((string) $text), true);
        $problem = json_last_error() !== JSON_ERROR_NONE
            ? 'invalid JSON: '.json_last_error_msg()
            : self::problem($data, $schema, 'answer');

        if ($problem !== null) {
            throw new \UnexpectedValueException("Model answer rejected, {$problem}");
        }

        return $data;
    }

    /**
     * First place where the value breaks the schema, or null when it fits.
     */
    protected static function problem(mixed $value, array $schema, string $path): ?string
    {
        $fits = match ($schema['type']) {
            'OBJECT' => is_array($value) && ($value === [] || ! array_is_list($value)),
            'ARRAY' => is_array($value) && array_is_list($value),
            'BOOLEAN' => is_bool($value),
            'INTEGER' => is_int($value),
            default => is_string($value) && in_array($value, $schema['enum'] ?? [$value], true),
        };

        if (! $fits) {
            return "{$path} is not a valid {$schema['type']}";
        }

        if ($schema['type'] === 'ARRAY') {
            foreach ($value as $i => $item) {
                if ($problem = self::problem($item, $schema['items'], "{$path}[{$i}]")) {
                    return $problem;
                }
            }
        }

        if ($schema['type'] === 'OBJECT') {
            foreach ($schema['properties'] as $key => $property) {
                if (! isset($value[$key])) {
                    if (in_array($key, $schema['required'] ?? [], true)) {
                        return "{$path}.{$key} is missing";
                    }

                    continue;
                }

                if ($problem = self::problem($value[$key], $property, "{$path}.{$key}")) {
                    return $problem;
                }
            }
        }

        return null;
    }

    /**
     * Turn a [{name, value}] list into the name => value map the app stores.
     */
    public static function pairsToMap(?array $pairs): array
    {
        return collect($pairs)
            ->filter(fn (array $pair) => trim($pair['name']) !== '' && trim($pair['value']) !== '')
            ->mapWithKeys(fn (array $pair) => [trim($pair['name']) => trim($pair['value'])])
            ->all();
    }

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
