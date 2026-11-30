<?php

namespace App\Services\Cart;

/**
 * The authoritative, priced view of a cart for specs 10 (coupon eligibility) and 11 (order creation).
 * Money values are decimal strings ("99.99").
 *
 * lines:       list<array{variant_id, product_id, category_id, quantity, unit_price, line_total}>
 * unavailable: list<array{variant_id, reason: 'OUT_OF_STOCK'|'UNAVAILABLE', available: int}>
 */
final class PricedCart
{
    /**
     * @param  list<array<string, mixed>>  $lines
     * @param  list<array<string, mixed>>  $unavailable
     */
    public function __construct(
        public readonly array $lines,
        public readonly string $merchandiseSubtotal,
        public readonly array $unavailable,
    ) {}
}
