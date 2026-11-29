<?php

namespace App\Http\Requests\Customer;

use App\Http\Requests\BaseFormRequest;

/** Profile name (02-customer 2.6). */
final class UpdateNameRequest extends BaseFormRequest
{
    public function authorize(): bool
    {
        return true; // guest routes, or behind auth:customer; the account is always the caller's own
    }

    public function rules(): array
    {
        return [
            'full_name' => ['required', 'string', 'max:255'],
        ];
    }
}
