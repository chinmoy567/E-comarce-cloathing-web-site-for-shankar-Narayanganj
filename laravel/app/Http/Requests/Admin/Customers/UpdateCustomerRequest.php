<?php

namespace App\Http\Requests\Admin\Customers;

use App\Enums\AreaUnitType;
use App\Enums\WardUnitType;
use App\Http\Requests\BaseFormRequest;
use Illuminate\Validation\Rule;

/**
 * Contact and address corrections only (05-admin-operations 5.7). Account type, phone number and anything on the login
 * record are not declared fields, so they are rejected (02-customer 2.9.8: promotion is customer-initiated).
 */
final class UpdateCustomerRequest extends BaseFormRequest
{
    public function authorize(): bool
    {
        return true; // gated by can:customer.update on the route
    }

    public function rules(): array
    {
        return [
            'full_name' => ['sometimes', 'string', 'min:2', 'max:255'],
            'email' => ['sometimes', 'nullable', 'email:rfc', 'max:255'],
            'division' => ['sometimes', 'string', 'max:100'],
            'district' => ['sometimes', 'string', 'max:100'],
            'area_unit_type' => ['sometimes', Rule::enum(AreaUnitType::class)],
            'area_unit_name' => ['sometimes', 'string', 'max:150'],
            'ward_unit_type' => ['sometimes', Rule::enum(WardUnitType::class)],
            'ward_unit_name' => ['sometimes', 'string', 'max:150'],
            'detailed_address' => ['sometimes', 'string', 'max:500'],
            'postal_code' => ['sometimes', 'nullable', 'string', 'max:20'],
        ];
    }

    /** @return array<string, mixed> */
    public function changes(): array
    {
        $out = [];
        foreach ($this->validated() as $key => $value) {
            $value = is_string($value) ? trim($value) : $value;
            $out[$key] = $value === '' ? null : $value;
        }

        return $out;
    }
}
