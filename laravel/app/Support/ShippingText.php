<?php

namespace App\Support;

use App\Enums\ShippingStrategy;
use App\Models\ShippingRate;

/** A shipping rate in words, for the back-office pages ("Flat ৳60.00", "Free over ৳2,000.00, otherwise ৳100.00"). */
final class ShippingText
{
    public static function rate(?ShippingRate $rate): string
    {
        if ($rate === null) {
            return 'No rate set';
        }

        return match ($rate->strategy) {
            ShippingStrategy::FREE => 'Free',
            ShippingStrategy::FLAT => 'Flat '.format_bdt($rate->flat_amount),
            ShippingStrategy::FREE_OVER_THRESHOLD => 'Free over '.format_bdt($rate->free_over_amount).', otherwise '.format_bdt($rate->flat_amount),
        };
    }
}
