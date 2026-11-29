<?php

namespace App\Enums;

/** coupons.customer_eligibility (§8.13). */
enum CustomerEligibility: string
{
    case ALL_CUSTOMERS = 'ALL_CUSTOMERS';
    case REGISTERED_CUSTOMERS_ONLY = 'REGISTERED_CUSTOMERS_ONLY';
    case SPECIFIC_CUSTOMER = 'SPECIFIC_CUSTOMER';
}
