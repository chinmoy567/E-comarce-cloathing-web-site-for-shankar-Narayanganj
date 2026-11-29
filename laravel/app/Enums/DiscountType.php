<?php

namespace App\Enums;

/** coupons.discount_type / orders.discount_type (10-coupon-discount §8.4b). */
enum DiscountType: string
{
    case PERCENTAGE = 'PERCENTAGE';
    case FIXED_AMOUNT = 'FIXED_AMOUNT';
}
