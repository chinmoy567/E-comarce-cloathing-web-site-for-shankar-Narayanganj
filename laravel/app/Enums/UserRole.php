<?php

namespace App\Enums;

/** 06-rbac.md §5.19. The column using it is created in spec 02. */
enum UserRole: string
{
    case Admin = 'ADMIN';
    case Manager = 'MANAGER';
    case Customer = 'CUSTOMER';
}
