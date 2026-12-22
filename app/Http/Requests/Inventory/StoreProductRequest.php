<?php

namespace App\Http\Requests\Inventory;

/**
 * Same allow-list as UpdateProductRequest; a new product must have a name and SKU.
 * ProductService::create sets organization_id, created_by and slug itself.
 */
class StoreProductRequest extends UpdateProductRequest
{
    public function authorize(): bool
    {
        return $this->user()->hasPermission('inventory.create');
    }

    public function rules(): array
    {
        $rules = parent::rules();
        $rules['name'] = 'required|string|max:255';
        $rules['sku'] = array_values(array_diff($rules['sku'], ['sometimes']));

        return $rules;
    }
}
