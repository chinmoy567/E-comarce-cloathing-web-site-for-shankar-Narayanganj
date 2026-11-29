<?php

namespace App\Http\Requests\Admin\Catalogue;

use App\Enums\ProductStatus;
use App\Http\Requests\BaseFormRequest;
use Illuminate\Validation\Rule;

/** A new category or subcategory. The slug is generated, never accepted. */
final class StoreCategoryRequest extends BaseFormRequest
{
    public function authorize(): bool
    {
        return true; // gated by can:<permission> on the route
    }

    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:150'],
            'parent_id' => ['nullable', 'uuid'],
            'description' => ['nullable', 'string', 'max:5000'],
            'display_order' => ['nullable', 'integer', 'between:0,100000'],
            'status' => ['nullable', Rule::enum(ProductStatus::class)],
        ];
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->input('name'))) {
            $this->merge(['name' => trim($this->input('name'))]);
        }
        if ($this->has('parent_id') && $this->input('parent_id') === '') {
            $this->merge(['parent_id' => null]);
        }
    }
}
