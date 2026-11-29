<?php

namespace App\Http\Requests\Admin\Catalogue;

use App\Enums\AttributeType;
use App\Http\Requests\BaseFormRequest;
use Illuminate\Validation\Rule;

/** A new attribute such as Size or Colour. */
final class StoreAttributeRequest extends BaseFormRequest
{
    public function authorize(): bool
    {
        return true; // gated by can:<permission> on the route
    }

    public function rules(): array
    {
        return [
            'type' => ['required', Rule::enum(AttributeType::class)],
            'name' => ['required', 'string', 'max:150'],
            'display_order' => ['nullable', 'integer', 'between:0,100000'],
        ];
    }
}
