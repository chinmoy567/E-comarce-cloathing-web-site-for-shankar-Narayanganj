<?php

namespace App\Http\Requests\Admin\Coupons;

use App\Http\Requests\ListRequest;

/** Page and pageSize of a coupon's usage list. */
final class CouponUsageListRequest extends ListRequest
{
    public function authorize(): bool
    {
        return true; // gated by can:coupon.usage.view on the route
    }
}
