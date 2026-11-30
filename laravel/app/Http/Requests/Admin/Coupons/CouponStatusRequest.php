<?php

namespace App\Http\Requests\Admin\Coupons;

use App\Enums\CouponStatus;
use App\Http\Requests\BaseFormRequest;
use Illuminate\Validation\Rule;

/** Activate or deactivate (needs coupon.status, a separate permission from coupon.update). */
final class CouponStatusRequest extends BaseFormRequest
{
    public function authorize(): bool
    {
        return true; // gated by can:coupon.status on the route
    }

    public function rules(): array
    {
        return ['status' => ['required', Rule::in([CouponStatus::ACTIVE->value, CouponStatus::DISABLED->value])]];
    }

    public function status(): CouponStatus
    {
        return CouponStatus::from($this->validated('status'));
    }
}
