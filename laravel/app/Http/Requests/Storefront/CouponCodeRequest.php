<?php

namespace App\Http\Requests\Storefront;

use App\Http\Requests\BaseFormRequest;

/**
 * A coupon code and nothing else. There is deliberately no subtotal, discount, total or time field: the unknown-field
 * rule rejects one (10-coupon §8.15a, §8.16, §8.5). The cart comes from the server-side cart.
 */
final class CouponCodeRequest extends BaseFormRequest
{
    public function authorize(): bool
    {
        return true; // guests apply coupons too (§8.1)
    }

    public function rules(): array
    {
        return ['code' => ['required', 'string', 'max:64']];
    }
}
