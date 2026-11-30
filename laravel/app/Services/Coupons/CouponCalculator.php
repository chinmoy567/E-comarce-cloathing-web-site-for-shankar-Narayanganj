<?php

namespace App\Services\Coupons;

use App\Enums\DiscountType;
use App\Support\Money;

/**
 * The one place a coupon's discount is computed (10-coupon §8.14, spec 10 open question 4). The preview and
 * the order-creation revalidation both call it, so they cannot differ by a paisa. Whole paisa integers, never
 * floats; the discount is rounded half-up once and is never more than the eligible subtotal. Shipping is not
 * an input, so it can never be discounted (§8.14c).
 */
final class CouponCalculator
{
    /** @return string decimal(12,2) */
    public static function discount(DiscountType $type, string $value, ?string $maximum, string $eligibleSubtotal): string
    {
        $eligible = Money::toMinor($eligibleSubtotal);
        $valueMinor = Money::toMinor($value);

        if ($type === DiscountType::PERCENTAGE) {
            // eligible x percent / 100 with percent = valueMinor / 100: half-up, in integers.
            $discount = intdiv(2 * $eligible * $valueMinor + 10000, 20000);
            if ($maximum !== null) {
                $discount = min($discount, Money::toMinor($maximum));
            }
        } else {
            $discount = $valueMinor;
        }

        return Money::fromMinor(max(0, min($discount, $eligible)));
    }

    /** "500.00" -> "500", "99.98" -> "99.98" (the message format of §8.22). */
    public static function display(string $amount): string
    {
        return str_ends_with($amount, '.00') ? substr($amount, 0, -3) : $amount;
    }
}
