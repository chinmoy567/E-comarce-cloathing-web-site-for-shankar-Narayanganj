<?php

namespace App\Enums;

/** 02-customer.md §2.9.4, 05-admin-operations.md §5.7: guest reference vs registered customer. */
enum AccountType: string
{
    case GUEST = 'GUEST';
    case REGISTERED = 'REGISTERED';
}
