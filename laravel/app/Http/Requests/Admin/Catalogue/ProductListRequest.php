<?php

namespace App\Http\Requests\Admin\Catalogue;

use App\Enums\ProductStatus;
use App\Http\Requests\ListRequest;
use Illuminate\Validation\Rule;

/** Search and filters of the admin product list. */
final class ProductListRequest extends ListRequest
{
    public function authorize(): bool
    {
        return true; // gated by can:<permission> on the route
    }

    protected function filters(): array
    {
        return [
            'q' => ['sometimes', 'nullable', 'string', 'max:100'],
            'category_id' => ['sometimes', 'nullable', 'uuid'],
            'status' => ['sometimes', 'nullable', Rule::enum(ProductStatus::class)],
            'stock' => ['sometimes', 'nullable', Rule::in(['out'])],
        ];
    }

    /** @return array{q?: ?string, category_id?: ?string, status?: ?string, stock?: ?string} */
    public function filterValues(): array
    {
        return array_intersect_key($this->validated(), array_flip(['q', 'category_id', 'status', 'stock']));
    }
}
