<?php

namespace App\Http\Requests\Customer;

use App\Http\Requests\BaseFormRequest;
use App\Rules\StrongPassword;

/** 02-customer 2.5 steps 7-9. The grant itself comes from the session. */
final class ResetPasswordRequest extends BaseFormRequest
{
    public function authorize(): bool
    {
        return true; // guest routes, or behind auth:customer; the account is always the caller's own
    }

    public function rules(): array
    {
        return [
            'new_password' => ['required', 'string', 'max:255', 'confirmed', new StrongPassword],
            'new_password_confirmation' => ['required', 'string'],
        ];
    }
}
