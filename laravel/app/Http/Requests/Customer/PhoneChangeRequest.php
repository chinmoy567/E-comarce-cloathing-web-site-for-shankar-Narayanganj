<?php

namespace App\Http\Requests\Customer;

use App\Http\Requests\BaseFormRequest;
use App\Rules\BangladeshPhone;

/** Phone change step 1: current password + the new number. */
final class PhoneChangeRequest extends BaseFormRequest
{
    public function authorize(): bool
    {
        return true; // guest routes, or behind auth:customer; the account is always the caller's own
    }

    public function rules(): array
    {
        return [
            'current_password' => ['required', 'string', 'max:255'],
            'phone_number' => ['required', 'string', 'max:32', new BangladeshPhone],
        ];
    }
}
