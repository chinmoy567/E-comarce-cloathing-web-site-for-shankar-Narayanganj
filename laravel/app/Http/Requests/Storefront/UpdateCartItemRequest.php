<?php

namespace App\Http\Requests\Storefront;

use App\Http\Requests\BaseFormRequest;

/** Replace a line's quantity. 0 is rejected: removing a line is a DELETE. */
final class UpdateCartItemRequest extends BaseFormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'quantity' => ['required', 'integer', 'between:1,99'],
        ];
    }
}
