<?php

namespace App\Enums;

/** coupons.product_eligibility (§8.12). v1 uses ALL_PRODUCTS only. */
enum ProductEligibility: string
{
    case ALL_PRODUCTS = 'ALL_PRODUCTS';
    case SPECIFIC_PRODUCTS = 'SPECIFIC_PRODUCTS';
    case SPECIFIC_CATEGORIES = 'SPECIFIC_CATEGORIES';
}
