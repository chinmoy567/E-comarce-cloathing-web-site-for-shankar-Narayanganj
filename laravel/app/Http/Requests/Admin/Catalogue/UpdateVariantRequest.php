<?php

namespace App\Http\Requests\Admin\Catalogue;

use App\Http\Requests\BaseFormRequest;
use Illuminate\Support\Facades\Gate;

/** Edit a variant. Stock is not editable here (inventory.manage route). Sending a price field needs product.price.manage: variant.manage alone cannot change money. */
final class UpdateVariantRequest extends BaseFormRequest
{
    public function authorize(): bool
    {
        $touchesPrice = $this->has('price') || $this->has('compare_at_price');

        return ! $touchesPrice || Gate::forUser($this->user('admin'))->allows('product.price.manage');
    }

    public function rules(): array
    {
        return [
            'sku' => ['sometimes', 'nullable', 'string', 'max:64'],
            'price' => ['sometimes', 'nullable', 'decimal:0,2', 'min:0', 'max:9999999999.99'],
            'compare_at_price' => ['sometimes', 'nullable', 'decimal:0,2', 'min:0', 'max:9999999999.99'],
            'low_stock_threshold' => ['sometimes', 'integer', 'min:0', 'max:1000000'],
            'is_active' => ['sometimes', 'boolean'],
            'attribute_value_ids' => ['sometimes', 'array', 'max:10'],
            'attribute_value_ids.*' => ['uuid'],
        ];
    }

    protected function prepareForValidation(): void
    {
        if (is_array($this->input('attribute_value_ids'))) {
            $this->merge(['attribute_value_ids' => array_values(array_filter($this->input('attribute_value_ids'), fn ($v) => $v !== '' && $v !== null))]);
        }
        foreach (['price', 'compare_at_price'] as $field) {
            if ($this->has($field) && $this->input($field) === '') {
                $this->merge([$field => null]);
            }
        }
    }

    /** @return array<string, mixed> */
    public function changes(): array
    {
        return $this->validated();
    }
}
