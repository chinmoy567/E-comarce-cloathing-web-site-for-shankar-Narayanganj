<?php

namespace App\Http\Requests\Storefront;

use App\Enums\AreaUnitType;
use App\Http\Requests\BaseFormRequest;
use Illuminate\Validation\Rule;

/**
 * POST /api/checkout/validate (spec 21). The cart is the server-side cart, so there are no lines here. The only
 * inputs are a coupon code and the delivery district and area type. A shipping, subtotal or total field is an
 * unknown field and is rejected, never silently ignored (11-security 11.4).
 */
final class CheckoutValidateRequest extends BaseFormRequest
{
    public function authorize(): bool
    {
        return true; // guests are priced too
    }

    public function rules(): array
    {
        return [
            'couponCode' => ['sometimes', 'nullable', 'string', 'max:64'],
            // Omitted for a registered customer: the profile address is used.
            'delivery' => ['sometimes', 'array'],
            'delivery.district' => ['required_with:delivery', 'string', 'max:100'],
            'delivery.areaUnitType' => ['required_with:delivery', Rule::enum(AreaUnitType::class)],
        ];
    }
}
