<?php

namespace App\Enums;

/** orders.payment_method (03-payment-order §3). */
enum PaymentMethod: string
{
    case BKASH = 'BKASH';
    case COD = 'COD';
}
