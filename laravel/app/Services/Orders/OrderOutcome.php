<?php

namespace App\Services\Orders;

use App\Models\Order;

/** The result of createOrder(): the order, and whether it is the replay of an earlier identical request. */
final readonly class OrderOutcome
{
    public function __construct(public Order $order, public bool $replayed) {}
}
