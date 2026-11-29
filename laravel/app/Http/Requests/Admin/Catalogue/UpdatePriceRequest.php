<?php

namespace App\Http\Requests\Admin\Catalogue;

use App\Http\Requests\BaseFormRequest;

/** Price of a product (needs product.price.manage). */
final class UpdatePriceRequest extends BaseFormRequest
{
    public function authorize(): bool
    {
        return true; // gated by can:<permission> on the route
    }

    public function rules(): array
    {
        return [
            'base_price' => ['required', 'decimal:0,2', 'min:0', 'max:9999999999.99'],
            'compare_at_price' => ['present', 'nullable', 'decimal:0,2', 'min:0', 'max:9999999999.99'],
        ];
    }

    protected function prepareForValidation(): void
    {
        if ($this->input('compare_at_price') === '') {
            $this->merge(['compare_at_price' => null]);
        }
    }
}
