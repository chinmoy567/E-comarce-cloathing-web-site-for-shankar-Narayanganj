<?php

namespace App\Http\Requests\Storefront;

use App\Enums\PaymentMethod;
use App\Http\Requests\BaseFormRequest;
use Illuminate\Validation\Rule;

/**
 * POST /api/orders (spec 11). Only the shape is checked here. The field-by-field guest rules (02-customer 2.9.3's
 * fail-fast order) belong to GuestCheckoutValidator, so they live in one place for every caller.
 *
 * There is no subtotal, discount, shipping or total field, and no cart or price: a money field is an unknown field
 * and is rejected (RejectsUnknownFields), never silently ignored (10-coupon 8.16, 11-security 11.8). A signed-in
 * customer sends no address either: their saved profile is used, so a tampered body cannot redirect their order.
 */
final class CreateOrderRequest extends BaseFormRequest
{
    public function authorize(): bool
    {
        return true; // guest checkout is unauthenticated by design (06-rbac 5.19)
    }

    public function rules(): array
    {
        $rules = [
            'idempotency_key' => ['required', 'uuid'],
            'payment_method' => ['required', Rule::enum(PaymentMethod::class)],
            'coupon_code' => ['sometimes', 'nullable', 'string', 'max:64'],
            'delivery_instructions' => ['sometimes', 'nullable', 'string', 'max:250'],
        ];

        // Only a guest sends a guest block, and a signed-in customer may not.
        if ($this->user('customer') === null) {
            $rules['guest'] = ['required', 'array'];
            foreach (['full_name', 'phone_number', 'email', 'division', 'district', 'area_unit_type', 'area_unit_name', 'ward_unit_type', 'ward_unit_name', 'detailed_address', 'postal_code'] as $field) {
                $rules["guest.$field"] = ['sometimes', 'nullable', 'string', 'max:500'];
            }
        }

        return $rules;
    }
}
