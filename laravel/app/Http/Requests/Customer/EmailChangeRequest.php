<?php

namespace App\Http\Requests\Customer;

use App\Http\Requests\BaseFormRequest;

/** Email change: the new address, confirmed by an emailed link. */
final class EmailChangeRequest extends BaseFormRequest
{
    public function authorize(): bool
    {
        return true; // guest routes, or behind auth:customer; the account is always the caller's own
    }

    public function rules(): array
    {
        return [
            'email' => ['required', 'email:rfc', 'max:255'],
        ];
    }
}
