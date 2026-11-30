<?php

namespace App\Http\Requests\Admin\Coupons;

use App\Enums\DiscountType;
use App\Http\Requests\ListRequest;
use Illuminate\Validation\Rule;

/** Page, search and filters of the coupon list (10-coupon §8.29). */
final class CouponListRequest extends ListRequest
{
    public const STATUSES = ['ACTIVE', 'SCHEDULED', 'EXPIRED', 'DRAFT', 'DISABLED', 'ARCHIVED'];

    public function authorize(): bool
    {
        return true; // gated by can:coupon.view on the route
    }

    protected function filters(): array
    {
        return [
            'q' => ['sometimes', 'nullable', 'string', 'max:100'],
            'status' => ['sometimes', 'nullable', Rule::in(self::STATUSES)],
            'discount_type' => ['sometimes', 'nullable', Rule::enum(DiscountType::class)],
        ];
    }

    /** @return array{q: ?string, status: ?string, discount_type: ?string} */
    public function filterValues(): array
    {
        return [
            'q' => $this->validated('q') ?: null,
            'status' => $this->validated('status') ?: null,
            'discount_type' => $this->validated('discount_type') ?: null,
        ];
    }
}
