<?php

namespace App\Http\Requests\Storefront;

use App\Http\Requests\BaseFormRequest;

/**
 * Add a variant to the cart. There is deliberately no price, subtotal or total field: the unknown-field
 * rule rejects one (spec 09, 10-coupon §8.15a, §8.16).
 */
final class AddCartItemRequest extends BaseFormRequest
{
    public function authorize(): bool
    {
        return true; // guests shop too (02-customer §2.9.1)
    }

    public function rules(): array
    {
        return [
            'variant_id' => ['required', 'uuid'],
            'quantity' => ['required', 'integer', 'between:1,99'],
        ];
    }
}
