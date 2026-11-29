<?php

namespace App\Http\Requests\Admin\Catalogue;

use App\Enums\ProductStatus;
use App\Http\Requests\BaseFormRequest;
use Illuminate\Validation\Rule;

/** Edit a category. Only the fields sent are changed; the slug is stable. */
final class UpdateCategoryRequest extends BaseFormRequest
{
    public function authorize(): bool
    {
        return true; // gated by can:<permission> on the route
    }

    public function rules(): array
    {
        return [
            'name' => ['sometimes', 'required', 'string', 'max:150'],
            'parent_id' => ['sometimes', 'nullable', 'uuid'],
            'description' => ['sometimes', 'nullable', 'string', 'max:5000'],
            'display_order' => ['sometimes', 'integer', 'between:0,100000'],
            'status' => ['sometimes', Rule::enum(ProductStatus::class)],
        ];
    }

    protected function prepareForValidation(): void
    {
        foreach (['parent_id', 'description'] as $field) {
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
