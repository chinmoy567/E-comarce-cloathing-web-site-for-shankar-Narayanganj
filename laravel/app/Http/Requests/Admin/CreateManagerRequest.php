<?php

namespace App\Http\Requests\Admin;

use App\Http\Requests\BaseFormRequest;
use App\Rules\StrongPassword;

/**
 * There is no `role` field: the only account this can create is a Manager, and
 * the unknown-field rule rejects any request that tries to send one.
 */
final class CreateManagerRequest extends BaseFormRequest
{
    public function authorize(): bool
    {
        return true; // gated by can:user.manager.create on the route and again in ManagerService
    }

    public function rules(): array
    {
        return [
            'user_identifier' => ['required', 'string', 'min:3', 'max:64', 'regex:/^[A-Za-z0-9._-]+$/', 'unique:users,user_identifier'],
            'password' => ['required', 'string', 'max:255', new StrongPassword],
            'permissions' => ['sometimes', 'array'],
            'permissions.*' => ['nullable', 'string', 'max:64'],
        ];
    }

    public function messages(): array
    {
        return [
            'user_identifier.regex' => 'Use letters, numbers, dots, dashes and underscores only.',
            'user_identifier.unique' => 'This User ID is already in use.',
        ];
    }

    /** @return list<string> */
    public function permissionKeys(): array
    {
        return array_values(array_filter($this->validated('permissions') ?? [], fn ($k) => is_string($k) && $k !== ''));
    }
}
