<?php

namespace App\Http\Requests\Customer;

use App\Http\Requests\BaseFormRequest;
use App\Rules\BangladeshPhone;

/** Phone change step 2: current password, the new number and the emailed code. */
final class PhoneChangeConfirmRequest extends BaseFormRequest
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
            'code' => ['required', 'digits:6'],
        ];
    }
}
