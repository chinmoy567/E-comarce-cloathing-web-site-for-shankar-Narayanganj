<?php

namespace App\Http\Requests\Storefront;

use App\Enums\AreaUnitType;
use App\Http\Requests\BaseFormRequest;
use Illuminate\Validation\Rule;

/**
 * GET /api/shipping/quote: a district and the Upazila/Thana type, nothing else. isMetropolitan is derived on the
 * server, so a client-supplied one (or a shipping amount) is rejected as an unknown field (spec 21).
 */
final class ShippingQuoteRequest extends BaseFormRequest
{
    public function authorize(): bool
    {
        return true; // public and advisory
    }

    public function rules(): array
    {
        return [
            'district' => ['required', 'string', 'max:100'],
            'areaUnitType' => ['required', Rule::enum(AreaUnitType::class)],
        ];
    }
}
