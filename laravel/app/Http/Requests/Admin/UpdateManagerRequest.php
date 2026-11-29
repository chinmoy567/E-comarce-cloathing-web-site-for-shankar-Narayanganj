<?php

namespace App\Http\Requests\Admin;

use App\Http\Requests\BaseFormRequest;
use App\Rules\StrongPassword;
use Illuminate\Validation\Rule;

/** Rename a Manager or set a new (temporary) password. No `role`, no `is_system_admin`. */
final class UpdateManagerRequest extends BaseFormRequest
{
    public function authorize(): bool
    {
        return true; // gated by can:user.manager.update on the route and again in ManagerService
    }

    public function rules(): array
    {
        return [
            'user_identifier' => [
                'sometimes', 'string', 'min:3', 'max:64', 'regex:/^[A-Za-z0-9._-]+$/',
                Rule::unique('users', 'user_identifier')->ignore($this->route('manager'), 'id'),
            ],
            'password' => ['sometimes', 'nullable', 'string', 'max:255', new StrongPassword],
        ];
    }

    public function messages(): array
    {
        return [
            'user_identifier.regex' => 'Use letters, numbers, dots, dashes and underscores only.',
            'user_identifier.unique' => 'This User ID is already in use.',
        ];
    }

    /** @return array{user_identifier?: string, password?: string} only the fields that were filled in */
    public function changes(): array
    {
        return array_filter($this->validated(), fn ($v) => $v !== null && $v !== '');
    }
}
