<?php

namespace App\Enums;

/**
 * 06-rbac.md §5.19: exactly these three roles. Mirrors the users_role_check
 * CHECK constraint; SUPER_ADMIN and STAFF do not exist.
 */
enum UserRole: string
{
    case ADMIN = 'ADMIN';
    case MANAGER = 'MANAGER';
    case CUSTOMER = 'CUSTOMER';
}
