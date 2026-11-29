<?php

namespace App\Enums;

/** 06-rbac.md §5.18 matrix values. */
enum PermissionTier: string
{
    case YES = 'YES';
    case ASSIGNED = 'ASSIGNED';
    case NO = 'NO';
}
