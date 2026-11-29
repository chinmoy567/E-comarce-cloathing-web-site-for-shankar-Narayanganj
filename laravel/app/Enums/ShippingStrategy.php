<?php

namespace App\Enums;

/** shipping_rates.strategy (spec 21). */
enum ShippingStrategy: string
{
    case FLAT = 'FLAT';
    case FREE = 'FREE';
    case FREE_OVER_THRESHOLD = 'FREE_OVER_THRESHOLD';
}
