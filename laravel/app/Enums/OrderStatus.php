<?php

namespace App\Enums;

/** orders.order_status, exactly the seven values of 07-order-state-machine §5.21. Shipment states
 * (SHIPPED, IN_TRANSIT, ...) are not order states (§5.21.4). */
enum OrderStatus: string
{
    case PENDING_CONFIRMATION = 'PENDING_CONFIRMATION';
    case COD_VERIFICATION_PENDING = 'COD_VERIFICATION_PENDING';
    case CONFIRMED = 'CONFIRMED';
    case PROCESSING = 'PROCESSING';
    case DELIVERED = 'DELIVERED';
    case CANCELLED = 'CANCELLED';
    case RETURNED = 'RETURNED';
}
