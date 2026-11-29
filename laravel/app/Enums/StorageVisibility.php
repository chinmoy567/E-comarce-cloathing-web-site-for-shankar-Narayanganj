<?php

namespace App\Enums;

/** storage_objects.visibility (spec 06). */
enum StorageVisibility: string
{
    case PUBLIC = 'PUBLIC';
    case PRIVATE = 'PRIVATE';
}
