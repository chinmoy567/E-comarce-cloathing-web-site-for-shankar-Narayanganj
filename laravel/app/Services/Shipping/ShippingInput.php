<?php

namespace App\Services\Shipping;

use Carbon\CarbonImmutable;

/**
 * What computeShipping() reads (spec 21). The subtotal is the merchandise subtotal AFTER the coupon discount.
 * `recordUnmatched` is true only at order creation: public advisory calls must not let an anonymous caller grow
 * the unmatched-district tally with junk.
 */
final readonly class ShippingInput
{
    public function __construct(
        public string $district,
        public bool $isMetropolitan,
        public string $merchandiseSubtotal,
        public CarbonImmutable $now,
        public bool $recordUnmatched = false,
    ) {}
}
