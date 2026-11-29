<?php

namespace App\Http\Requests\Admin\Catalogue;

use App\Http\Requests\BaseFormRequest;
use Illuminate\Support\Facades\Gate;

/** A new variant. A price on it needs product.price.manage as well, so there is no way around the price permission. */
final class StoreVariantRequest extends BaseFormRequest
{
    public function authorize(): bool
    {
        $hasPrice = $this->filled('price') || $this->filled('compare_at_price');

        return ! $hasPrice || Gate::forUser($this->user('admin'))->allows('product.price.manage');
    }

    public function rules(): array
    {
        return [
            'sku' => ['nullable', 'string', 'max:64'],
            'price' => ['nullable', 'decimal:0,2', 'min:0', 'max:9999999999.99'],
            'compare_at_price' => ['nullable', 'decimal:0,2', 'min:0', 'max:9999999999.99'],
            'stock_quantity' => ['required', 'integer', 'min:0', 'max:1000000'],
            'low_stock_threshold' => ['nullable', 'integer', 'min:0', 'max:1000000'],
            'attribute_value_ids' => ['nullable', 'array', 'max:10'],
            'attribute_value_ids.*' => ['uuid'],
        ];
    }

    /** The "None" choice of an option arrives as an empty string: drop it. */
    protected function prepareForValidation(): void
    {
        if (is_array($this->input('attribute_value_ids'))) {
            $this->merge(['attribute_value_ids' => array_values(array_filter($this->input('attribute_value_ids'), fn ($v) => $v !== '' && $v !== null))]);
        }
    }
}
