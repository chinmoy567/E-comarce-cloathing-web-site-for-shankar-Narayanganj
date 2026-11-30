<?php

namespace App\Services\Checkout;

use App\Enums\DiscountType;
use App\Services\Shipping\ShippingQuote;

/** The server's price of a checkout (spec 21 CheckoutPricing). Money values are decimal(12,2) strings. */
final readonly class CheckoutPricingResult
{
    public function __construct(
        public string $subtotal,
        public string $discountAmount,
        public ShippingQuote $shipping,
        public string $totalAmount,
        public ?string $couponCode,
        public ?string $couponMessage,
        // What order creation snapshots onto the order (10-coupon 8.23). Null when no coupon applied.
        public ?string $couponId = null,
        public ?DiscountType $couponDiscountType = null,
        public ?string $couponEligibleSubtotal = null,
    ) {}

    /** The CheckoutPricing body the storefront reads. The internal zone code is never part of it. */
    public function toResponse(): array
    {
        return [
            'currency' => 'BDT',
            'subtotal' => $this->subtotal,
            'discountAmount' => $this->discountAmount,
            'shippingAmount' => $this->shipping->amount,
            'totalAmount' => $this->totalAmount,
            'appliedCoupon' => $this->couponCode === null ? null : ['code' => $this->couponCode, 'discountAmount' => $this->discountAmount],
            'couponMessage' => $this->couponMessage,
            'shipping' => [
                'zoneName' => $this->shipping->zoneName,
                'freeShippingApplied' => $this->shipping->freeShippingApplied,
                'freeShippingRemaining' => $this->shipping->freeShippingRemaining,
            ],
        ];
    }
}
