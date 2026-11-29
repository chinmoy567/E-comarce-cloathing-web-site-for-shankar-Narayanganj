<?php

namespace App\Http\Requests\Admin;

use App\Http\Requests\BaseFormRequest;
use App\Rules\StrongPassword;

/** Self-service password change (also the forced first-login change). */
final class ChangePasswordRequest extends BaseFormRequest
{
    public function authorize(): bool
    {
        return true; // behind auth:admin; it only ever changes the caller's own password
    }

    public function rules(): array
    {
        return [
            'current_password' => ['required', 'string', 'current_password:admin'],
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
