<?php

namespace App\Services\Orders;

use App\Enums\PaymentMethod;
use App\Models\Cart;

/**
 * Everything order creation may take from the caller. There is deliberately no money field: subtotal, discount,
 * shipping and total are computed on the server (10-coupon 8.16, 11-security 11.8).
 */
final readonly class CreateOrderCommand
{
    /**
     * @param  ?string  $customerId  the signed-in customer's id, or null for a guest
     * @param  ?array<string, mixed>  $guest  the 02-customer 2.9.2 fields, as submitted (guest path only)
     */
    public function __construct(
        public string $idempotencyKey,
        public PaymentMethod $paymentMethod,
        public ?string $couponCode,
        public ?string $deliveryInstructions,
        public ?string $customerId,
        public ?array $guest,
        public ?Cart $cart,
    ) {}
}
