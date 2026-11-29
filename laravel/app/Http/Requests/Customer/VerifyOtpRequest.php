<?php

namespace App\Http\Requests\Customer;

use App\Http\Requests\BaseFormRequest;

/** 02-customer 2.5 steps 5-6. */
final class VerifyOtpRequest extends BaseFormRequest
{
    public function authorize(): bool
    {
        return true; // guest routes, or behind auth:customer; the account is always the caller's own
    }

    public function rules(): array
    {
        return [
            'email' => ['required', 'email:rfc', 'max:255'],
            'code' => ['required', 'digits:6'],
        ];
    }
}
