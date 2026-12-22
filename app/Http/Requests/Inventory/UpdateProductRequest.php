<?php

namespace App\Http\Requests\Inventory;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Allow-list for product updates (web and API). Only fields listed here reach
 * the model; system fields (organization_id, created_by, quantities owned by
 * reservations, sales counters, part-out links) are never accepted. Enum values
 * mirror the CHECK constraints on the products table.
 */
class UpdateProductRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->hasPermission('inventory.update');
    }

    public function rules(): array
    {
        $organizationId = $this->user()->organization_id;
        $productId = $this->route('product')?->id;
        $inOrg = fn (string $table) => Rule::exists($table, 'id')->where('organization_id', $organizationId);
        $uniqueInOrg = fn (string $column) => Rule::unique('products', $column)
            ->where('organization_id', $organizationId)
            ->ignore($productId);

        return [
            // Basic Information
            'name' => 'sometimes|required|string|max:255',
            'slug' => ['sometimes', 'required', 'string', 'max:255', $uniqueInOrg('slug')],
            'short_description' => 'nullable|string|max:500',
            'description' => 'nullable|string|max:65535',
            'sku' => ['sometimes', 'required', 'string', 'max:100', $uniqueInOrg('sku')],
            'barcode' => ['nullable', 'string', 'max:100', $uniqueInOrg('barcode')],
            'upc' => 'nullable|string|max:50',
            'ean' => 'nullable|string|max:50',
            'mpn' => 'nullable|string|max:100',

            // Classification
            'category_id' => ['nullable', $inOrg('categories')],
            'brand_id' => ['nullable', $inOrg('brands')],
            'type' => 'sometimes|in:simple,variable,bundle,digital',
            'status' => 'sometimes|in:draft,active,inactive,discontinued,sold,archived',

            // Pricing (blank means 0; see prepareForValidation)
            'cost_price' => 'sometimes|numeric|min:0|max:999999.99',
            'selling_price' => 'sometimes|numeric|min:0|max:999999.99',
            'msrp' => 'nullable|numeric|min:0|max:999999.99',
            'currency' => 'sometimes|string|size:3',

            // Inventory
            'track_inventory' => 'sometimes|boolean',
            'manage_stock' => 'sometimes|boolean',
            'stock_quantity' => 'sometimes|integer|min:0',
            'low_stock_threshold' => 'sometimes|integer|min:0',
            'allow_backorders' => 'sometimes|boolean',

            // Physical Properties
            'weight' => 'nullable|numeric|min:0|max:9999.999',
            'length' => 'nullable|numeric|min:0|max:9999.99',
            'width' => 'nullable|numeric|min:0|max:9999.99',
            'height' => 'nullable|numeric|min:0|max:9999.99',

            // Shipping
            'requires_shipping' => 'sometimes|boolean',
            'shipping_class' => 'nullable|string|max:100',
            'tax_class' => 'nullable|string|max:100',

            // Condition (eBay condition codes, as constrained in the database)
            'condition' => 'nullable|in:NEW,NEW_OTHER,NEW_WITH_DEFECTS,MANUFACTURER_REFURBISHED,CERTIFIED_REFURBISHED,USED_EXCELLENT,USED_VERY_GOOD,USED_GOOD,USED_ACCEPTABLE,FOR_PARTS_OR_NOT_WORKING',
            'condition_description' => 'nullable|string|max:1000',

            // SEO
            'seo_title' => 'nullable|string|max:255',
            'seo_description' => 'nullable|string|max:500',
            'search_keywords' => 'nullable|string|max:500',

            // Attributes
            'attributes' => 'nullable|array',

            // Marketplace sync overrides
            'marketplace_overrides' => 'nullable|array',
            'marketplace_overrides.*' => 'nullable',

            // Images (ProductService scopes image ids to this product)
            'featured_image' => 'nullable|string|max:500',
            'gallery_images' => 'nullable|array',
            'gallery_images.*' => 'string|max:500',
            'images' => 'nullable|array',
            'images.*.id' => 'nullable|integer',
            'images.*.url' => 'required_with:images|string|max:500',
            'images.*.alt_text' => 'nullable|string|max:255',
            'images.*.sort_order' => 'nullable|integer|min:0',
            'images_to_delete' => 'nullable|array',
            'images_to_delete.*' => 'integer',

            // Publishing
            'published_at' => 'nullable|date',
        ];
    }

    public function messages(): array
    {
        return [
            'name.required' => 'Product name is required.',
            'sku.required' => 'SKU is required.',
            'sku.unique' => 'This SKU is already in use.',
            'barcode.unique' => 'This barcode is already in use.',
            'selling_price.min' => 'Selling price must be at least 0.',
            'category_id.exists' => 'The selected category does not exist.',
            'brand_id.exists' => 'The selected brand does not exist.',
        ];
    }

    protected function prepareForValidation(): void
    {
        // The edit form sends '' for a 0 cost or price; the columns are NOT NULL DEFAULT 0
        foreach (['cost_price', 'selling_price'] as $field) {
            if ($this->has($field) && $this->input($field) === null) {
                $this->merge([$field => 0]);
            }
        }
    }
}
