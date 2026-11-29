<?php

namespace App\Http\Requests\Admin\Catalogue;

use App\Http\Requests\BaseFormRequest;

/** A new value of an attribute, such as M or Black. */
final class StoreAttributeValueRequest extends BaseFormRequest
{
    public function authorize(): bool
    {
        return true; // gated by can:<permission> on the route
    }

    public function rules(): array
    {
        return [
            'value' => ['required', 'string', 'max:150'],
            'display_order' => ['nullable', 'integer', 'between:0,100000'],
        ];
    }
}
