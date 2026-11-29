<?php

namespace App\Http\Requests\Admin\Catalogue;

use App\Http\Requests\BaseFormRequest;

/** Name, SKU, description, category, weight and the featured flag. Price, status and stock are rejected: they have their own routes and permissions. */
final class UpdateProductRequest extends BaseFormRequest
{
    public function authorize(): bool
    {
        return true; // gated by can:<permission> on the route
    }

    public function rules(): array
    {
        return [
            'category_id' => ['sometimes', 'uuid'],
            'acknowledge_inactive_category' => ['sometimes', 'boolean'],
            'name' => ['sometimes', 'required', 'string', 'max:200'],
            'sku' => ['sometimes', 'nullable', 'string', 'max:64'],
            'description' => ['sometimes', 'nullable', 'string', 'max:20000'],
            'weight_grams' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:1000000'],
            'is_featured' => ['sometimes', 'boolean'],
        ];
    }

    /** @return array<string, mixed> */
    public function changes(): array
    {
        return $this->validated();
    }
}
