<?php

namespace App\Http\Requests\Admin\Catalogue;

use App\Enums\ProductStatus;
use App\Http\Requests\BaseFormRequest;
use Illuminate\Validation\Rule;

/** Active or Inactive (needs product.visibility.manage). */
final class UpdateVisibilityRequest extends BaseFormRequest
{
    public function authorize(): bool
    {
        return true; // gated by can:<permission> on the route
    }

    public function rules(): array
    {
        return ['status' => ['required', Rule::enum(ProductStatus::class)]];
    }

    public function status(): ProductStatus
    {
        return ProductStatus::from($this->validated('status'));
    }
}
