<?php

namespace App\Enums;

/** carts.status (spec 09). */
enum CartStatus: string
{
    case ACTIVE = 'ACTIVE';
    case CONVERTED = 'CONVERTED';
    case ABANDONED = 'ABANDONED';
}
