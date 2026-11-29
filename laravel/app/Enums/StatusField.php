<?php

namespace App\Enums;

/** order_status_history.status_field: which of the three independent status fields changed (§5.21.11). */
enum StatusField: string
{
    case ORDER_STATUS = 'order_status';
    case PAYMENT_STATUS = 'payment_status';
    case SHIPMENT_STATUS = 'shipment_status';
}
