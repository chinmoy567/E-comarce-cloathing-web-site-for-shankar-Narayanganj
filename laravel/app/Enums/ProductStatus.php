<?php

namespace App\Enums;

/** products.status / categories.status (05-admin-operations §5.1). OUT_OF_STOCK is not a value:
 * it is derived from variant stock at read time. */
enum ProductStatus: string
{
    case ACTIVE = 'ACTIVE';
    case INACTIVE = 'INACTIVE';
}
