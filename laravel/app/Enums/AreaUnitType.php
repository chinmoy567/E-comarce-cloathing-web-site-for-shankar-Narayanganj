<?php

namespace App\Enums;

/** 02-customer.md §2.2 note: one Upazila/Thana field with this discriminator. */
enum AreaUnitType: string
{
    case UPAZILA = 'UPAZILA';
    case THANA = 'THANA';
}
