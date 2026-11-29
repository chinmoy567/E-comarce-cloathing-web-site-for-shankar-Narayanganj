<?php

namespace App\Http\Requests\Admin;

use App\Http\Requests\BaseFormRequest;

/** The full set of ASSIGNED permissions the Manager should hold (an empty list revokes all). */
final class SetManagerPermissionsRequest extends BaseFormRequest
{
    public function authorize(): bool
    {
        return true; // gated by can:permission.assign on the route and again in ManagerService
    }

    public function rules(): array
    {
        return [
            'permissions' => ['present', 'array'],
            // The form always sends one empty entry so that "nothing ticked" still arrives as an array.
            'permissions.*' => ['nullable', 'string', 'max:64'],
        ];
    }

    /** @return list<string> */
    public function permissionKeys(): array
    {
        return array_values(array_filter($this->validated('permissions') ?? [], fn ($k) => is_string($k) && $k !== ''));
    }
}
