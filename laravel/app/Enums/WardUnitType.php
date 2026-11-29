<?php

namespace App\Enums;

/** 02-customer.md §2.2 note: one Union/Ward field with this discriminator. */
enum WardUnitType: string
{
    case UNION = 'UNION';
    case WARD = 'WARD';
}
