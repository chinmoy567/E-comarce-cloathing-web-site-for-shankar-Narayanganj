<?php

namespace App\Http\Requests\Admin\Catalogue;

use App\Http\Requests\BaseFormRequest;
use Illuminate\Support\Facades\Gate;

/** A new product with its variants. No slug, status or image field: the slug is generated, a product starts inactive, images have their own page. */
final class StoreProductRequest extends BaseFormRequest
{
    /** product.create (route) lets a user set the product price; a per-variant price also needs product.price.manage. */
    public function authorize(): bool
    {
        $variantPrices = collect($this->input('variants', []))
            ->filter(fn ($v) => is_array($v) && (filled($v['price'] ?? null) || filled($v['compare_at_price'] ?? null)));

        return $variantPrices->isEmpty() || Gate::forUser($this->user('admin'))->allows('product.price.manage');
    }

    public function rules(): array
    {
        return [
            'category_id' => ['required', 'uuid'],
            'acknowledge_inactive_category' => ['sometimes', 'boolean'],
            'name' => ['required', 'string', 'max:200'],
            'sku' => ['nullable', 'string', 'max:64'],
            'description' => ['nullable', 'string', 'max:20000'],
            'base_price' => ['required', 'decimal:0,2', 'min:0', 'max:9999999999.99'],
            'compare_at_price' => ['nullable', 'decimal:0,2', 'gte:base_price', 'max:9999999999.99'],
            'weight_grams' => ['nullable', 'integer', 'min:0', 'max:1000000'],
            'is_featured' => ['sometimes', 'boolean'],
            'variants' => ['required', 'array', 'min:1', 'max:100'],
            'variants.*.sku' => ['nullable', 'string', 'max:64'],
            'variants.*.price' => ['nullable', 'decimal:0,2', 'min:0', 'max:9999999999.99'],
            'variants.*.compare_at_price' => ['nullable', 'decimal:0,2', 'min:0', 'max:9999999999.99'],
            'variants.*.stock_quantity' => ['required', 'integer', 'min:0', 'max:1000000'],
            'variants.*.low_stock_threshold' => ['nullable', 'integer', 'min:0', 'max:1000000'],
            'variants.*.attribute_value_ids' => ['nullable', 'array', 'max:10'],
            'variants.*.attribute_value_ids.*' => ['uuid'],
        ];
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->input('name'))) {
            $this->merge(['name' => trim($this->input('name'))]);
        }
        // The "None" choice of an option arrives as an empty string: drop it.
        if (is_array($this->input('variants'))) {
            $variants = array_map(function ($v) {
                if (is_array($v) && is_array($v['attribute_value_ids'] ?? null)) {
                    $v['attribute_value_ids'] = array_values(array_filter($v['attribute_value_ids'], fn ($id) => $id !== '' && $id !== null));
                }

                return $v;
            }, $this->input('variants'));
            $this->merge(['variants' => array_values($variants)]);
        }
    }
}
