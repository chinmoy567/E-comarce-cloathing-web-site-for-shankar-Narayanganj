<?php

namespace App\Services\Checkout;

use App\Enums\AreaUnitType;
use App\Services\Cart\PricedCart;
use App\Services\Coupons\CouponValidationInput;
use App\Services\Coupons\CouponValidator;
use App\Services\Shipping\ShippingCalculator;
use App\Services\Shipping\ShippingInput;
use App\Support\Money;
use Carbon\CarbonImmutable;

/**
 * The one pricing function (spec 21): cart subtotal -> coupon engine -> discount -> computeShipping on the
 * discounted subtotal -> total. The checkout preview and spec 11's order creation both call it, so a preview
 * and the placed order cannot disagree. The coupon engine never sees a shipping figure (so shipping can never
 * help a coupon qualify, 10-coupon 8.10) and shipping is never discounted (8.14c).
 *
 * The metropolitan rule is fixed here: isMetropolitan = (area unit type is THANA), derived on the server from
 * the stored or submitted address and never sent by the client (spec 21 contract additions).
 */
final class CheckoutPricing
{
    public function __construct(
        private readonly CouponValidator $coupons,
        private readonly ShippingCalculator $shipping,
    ) {}

    public function priceCheckout(
        PricedCart $cart,
        ?string $couponCode,
        string $district,
        AreaUnitType $areaUnitType,
        ?string $customerId,
        bool $isRegistered,
        CarbonImmutable $now,
        bool $recordUnmatched = false,
    ): CheckoutPricingResult {
        $subtotal = Money::toMinor($cart->merchandiseSubtotal);

        $discount = 0;
        $appliedCode = null;
        $couponId = $couponType = $couponEligible = null;
        $message = null;
        if ($couponCode !== null && trim($couponCode) !== '') {
            $result = $this->coupons->validate(new CouponValidationInput($couponCode, $cart->lines, $customerId, $isRegistered, $now));
            if ($result->valid) {
                $discount = Money::toMinor($result->discountAmount);
                $appliedCode = $result->code;
                $couponId = $result->couponId;
                $couponType = $result->discountType;
                $couponEligible = $result->eligibleSubtotal;
            }
            $message = $result->message;
        }

        $quote = $this->shipping->computeShipping(new ShippingInput(
            $district,
            $areaUnitType === AreaUnitType::THANA,
            Money::fromMinor($subtotal - $discount),
            $now,
            $recordUnmatched,
        ));

        return new CheckoutPricingResult(
            Money::fromMinor($subtotal),
            Money::fromMinor($discount),
            $quote,
            Money::fromMinor($subtotal - $discount + Money::toMinor($quote->amount)),
            $appliedCode,
            $message,
            $couponId,
            $couponType,
            $couponEligible,
        );
    }
}
