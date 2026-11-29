<?php

namespace App\Http\Requests\Customer;

use App\Http\Requests\BaseFormRequest;
use App\Rules\StrongPassword;

/** Customer password change (02-customer 2.6). */
final class ChangeCustomerPasswordRequest extends BaseFormRequest
{
    public function authorize(): bool
    {
        return true; // guest routes, or behind auth:customer; the account is always the caller's own
    }

    public function rules(): array
    {
        return [
            'current_password' => ['required', 'string', 'current_password:customer'],
            'new_password' => ['required', 'string', 'max:255', 'confirmed', 'different:current_password', new StrongPassword],
            'new_password_confirmation' => ['required', 'string'],
        ];
    }

    public function messages(): array
    {
        return [
            'current_password.current_password' => 'The current password is not correct.',
            'new_password.different' => 'The new password must be different from the current one.',
        ];
    }
}
