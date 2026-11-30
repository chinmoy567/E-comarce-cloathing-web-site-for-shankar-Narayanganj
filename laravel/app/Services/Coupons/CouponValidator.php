<?php

namespace App\Services\Coupons;

use App\Enums\CouponStatus;
use App\Enums\CustomerEligibility;
use App\Models\Coupon;
use App\Models\CouponUsage;
use App\Support\Money;
use Illuminate\Support\Str;

/**
 * The only coupon validator (10-coupon §8.6, §8.20). The preview route and order creation (spec 11) both call
 * it: guests and registered customers share this one function. Checks run in the fixed §8.6 order and stop at
 * the first failure, so a coupon that fails several always returns the earliest message. Reads only; the
 * transaction-safe usage record is CouponService::recordCouponUsage().
 */
final class CouponValidator
{
    public const MSG_INVALID = 'Invalid coupon code.';

    public const MSG_NOT_STARTED = 'This coupon is not active yet.';

    public const MSG_EXPIRED = 'This coupon has expired.';

    public const MSG_LIMIT_REACHED = 'This coupon has reached its usage limit.';

    public const MSG_ALREADY_USED = 'You have already used this coupon.';

    public const MSG_REGISTERED_ONLY = 'This coupon is available only to registered customers.';

    /** 10-coupon §8.4a: trimmed and uppercased, the same rule as the stored code_normalized column. */
    public static function normalize(string $code): string
    {
        return Str::upper(trim($code));
    }

    public function validate(CouponValidationInput $input): CouponValidationResult
    {
        $normalized = self::normalize($input->code);
        $coupon = $normalized === '' ? null : Coupon::query()->where('code_normalized', $normalized)->first();

        // 0 and 1: unknown, DRAFT, DISABLED and archived are indistinguishable (§8.22, §8.28).
        if ($coupon === null || $coupon->status !== CouponStatus::ACTIVE || $coupon->is_archived) {
            return CouponValidationResult::invalid(self::MSG_INVALID);
        }

        // 2: the validity window, on the server clock only (§8.5). Nothing is stored as EXPIRED.
        if ($input->now->lt($coupon->starts_at)) {
            return CouponValidationResult::invalid(self::MSG_NOT_STARTED);
        }
        if ($input->now->gt($coupon->expires_at)) {
            return CouponValidationResult::invalid(self::MSG_EXPIRED);
        }

        // 3: total usage limit.
        if ($coupon->usage_limit !== null && $coupon->usage_count >= $coupon->usage_limit) {
            return CouponValidationResult::invalid(self::MSG_LIMIT_REACHED);
        }

        // 4: per-customer limit. A guest with no phone yet has no customer reference: skipped here and
        // enforced at order creation (§8.8, spec 10 open question 3).
        if ($coupon->per_customer_limit !== null && $input->customerId !== null) {
            $used = CouponUsage::query()->where('coupon_id', $coupon->id)->where('customer_id', $input->customerId)->count();
            if ($used >= $coupon->per_customer_limit) {
                return CouponValidationResult::invalid(self::MSG_ALREADY_USED);
            }
        }

        // 5: customer eligibility. SPECIFIC_CUSTOMER is modelled but not enforced in v1 (§8.13).
        if ($coupon->customer_eligibility === CustomerEligibility::REGISTERED_CUSTOMERS_ONLY && ! $input->isRegistered) {
            return CouponValidationResult::invalid(self::MSG_REGISTERED_ONLY);
        }

        // 6: product and category eligibility is skipped in v1: every coupon is ALL_PRODUCTS (§8.12).
        $subtotal = 0;
        foreach ($input->lines as $line) {
            $subtotal += Money::toMinor((string) $line['line_total']);
        }
        $eligible = Money::fromMinor($subtotal);

        // 7: minimum order, against the eligible merchandise subtotal.
        if ($coupon->minimum_order_amount !== null && $subtotal < Money::toMinor($coupon->minimum_order_amount)) {
            return CouponValidationResult::invalid('This coupon requires a minimum order of ৳'.CouponCalculator::display($coupon->minimum_order_amount).'.');
        }

        $discount = CouponCalculator::discount($coupon->discount_type, $coupon->discount_value, $coupon->maximum_discount_amount, $eligible);

        return CouponValidationResult::valid($coupon->id, $coupon->code, $coupon->discount_type, $coupon->discount_value, $eligible, $discount);
    }
}
