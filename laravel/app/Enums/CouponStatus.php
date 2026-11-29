<?php

namespace App\Enums;

/** coupons.status (§8.6). EXPIRED is not a value: it is computed (ACTIVE and past expires_at). */
enum CouponStatus: string
{
    case DRAFT = 'DRAFT';
    case ACTIVE = 'ACTIVE';
    case DISABLED = 'DISABLED';
}
