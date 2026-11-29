<?php

namespace App\Http\Requests\Customer;

use App\Http\Requests\BaseFormRequest;

/** 02-customer 2.5 step 2. */
final class ForgotPasswordRequest extends BaseFormRequest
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
