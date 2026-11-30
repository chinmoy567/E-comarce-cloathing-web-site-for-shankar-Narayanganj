<?php

namespace App\Events;

/**
 * Emitted once, after commit, by the write that sets order_status = CONFIRMED (08-analytics-meta 6.3). Spec 18
 * subscribes to send the Purchase event. A listener failure never reaches the order (6.8).
 */
final readonly class OrderConfirmed
{
    public function __construct(
        public string $orderId,
        public string $orderNumber,
        public string $totalAmount,
    ) {}
}
