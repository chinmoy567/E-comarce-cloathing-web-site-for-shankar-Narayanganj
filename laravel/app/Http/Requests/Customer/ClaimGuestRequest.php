<?php

namespace App\Http\Requests\Customer;

use App\Http\Requests\BaseFormRequest;
use App\Rules\BangladeshPhone;
use App\Rules\StrongPassword;

/** 02-customer 2.9.8: phone + a matching Order Number + a new password. */
final class ClaimGuestRequest extends BaseFormRequest
{
    public function authorize(): bool
    {
        return true; // guest routes, or behind auth:customer; the account is always the caller's own
    }

    public function rules(): array
    {
        return [
            'phone_number' => ['required', 'string', 'max:32', new BangladeshPhone],
            'order_number' => ['required', 'string', 'max:100'],
            'password' => ['required', 'string', 'max:255', 'confirmed', new StrongPassword],
            'password_confirmation' => ['required', 'string'],
        ];
    }
}
