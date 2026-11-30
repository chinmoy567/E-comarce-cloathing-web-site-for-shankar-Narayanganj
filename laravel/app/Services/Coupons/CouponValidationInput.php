<?php

namespace App\Services\Coupons;

use Carbon\CarbonImmutable;

/**
 * What the engine needs to judge a coupon (spec 10). `lines` come from CartPricingService, never from the
 * client; `now` is the server clock, passed in so tests can pin it (10-coupon §8.5).
 */
final class CouponValidationInput
{
    /**
     * @param  list<array<string, mixed>>  $lines  variant_id, product_id, category_id, quantity, unit_price, line_total
     * @param  ?string  $customerId  null for a guest who has not given a phone number yet
     */
    public function __construct(
        public readonly string $code,
        public readonly array $lines,
        public readonly ?string $customerId,
        public readonly bool $isRegistered,
        public readonly CarbonImmutable $now,
    ) {}
}
