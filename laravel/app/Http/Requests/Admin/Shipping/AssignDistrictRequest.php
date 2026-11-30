<?php

namespace App\Http\Requests\Admin\Shipping;

use App\Http\Requests\BaseFormRequest;

/** POST settings/shipping/unmatched: map an unmatched district to a zone. */
final class AssignDistrictRequest extends BaseFormRequest
{
    public function authorize(): bool
    {
        return true; // gated by can:system.configure on the route
    }

    public function rules(): array
    {
        return [
            'district' => ['required', 'string', 'max:100'],
            'zone_id' => ['required', 'uuid', 'exists:shipping_zones,id'],
            'metro_only' => ['sometimes', 'boolean'],
        ];
    }
}
