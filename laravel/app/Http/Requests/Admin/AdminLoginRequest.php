<?php

namespace App\Http\Requests\Admin;

use App\Http\Requests\BaseFormRequest;

/** Back-office login. Open to guests; the route's guest:admin middleware keeps signed-in staff out. */
final class AdminLoginRequest extends BaseFormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'user_identifier' => ['required', 'string', 'max:64'],
            'password' => ['required', 'string', 'max:255'],
        ];
    }
}
