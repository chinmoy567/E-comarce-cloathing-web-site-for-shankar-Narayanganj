<?php

namespace App\Http\Requests\Admin\Orders;

use App\Enums\AreaUnitType;
use App\Enums\WardUnitType;
use App\Http\Requests\BaseFormRequest;
use App\Rules\BangladeshPhone;
use App\Support\Phone;
use Illuminate\Validation\Rule;

/**
 * 05-admin-operations 5.2 "update order information": a deliberate whitelist. A status, an amount, the coupon snapshot
 * or a line item is not a declared field, so it is rejected by the unknown-field rule (11-security-hardening 11.6).
 */
final class UpdateOrderRequest extends BaseFormRequest
{
    public function authorize(): bool
    {
        return true; // gated by can:order.update on the route
    }

    public function rules(): array
    {
        return [
            'delivery_instructions' => ['sometimes', 'nullable', 'string', 'max:250'],
            'internal_note' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'full_name' => ['sometimes', 'string', 'min:2', 'max:255'],
            'phone_number' => ['sometimes', 'string', new BangladeshPhone],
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

    /** @return array<string, mixed> trimmed; empty optional text becomes NULL; the phone is normalised */
    public function changes(): array
    {
        $out = [];
        foreach ($this->validated() as $key => $value) {
            $value = is_string($value) ? trim($value) : $value;
            $out[$key] = $value === '' ? null : $value;
        }
        if (isset($out['phone_number'])) {
            $out['phone_number'] = Phone::normalize($out['phone_number']);
        }

        return $out;
    }
}
