<?php

namespace App\Models;

use App\Enums\PermissionTier;
use Illuminate\Database\Eloquent\Model;

/**
 * One row of the 06-rbac.md §5.18 permission catalogue. Reference data: written
 * only by PermissionSeeder, read by PermissionService.
 */
class Permission extends Model
{
    protected $primaryKey = 'key';

    protected $keyType = 'string';

    public $incrementing = false;

    public $timestamps = false;

    protected $guarded = ['*'];

    protected function casts(): array
    {
        return [
            'admin_tier' => PermissionTier::class,
            'manager_tier' => PermissionTier::class,
            'is_administrative' => 'boolean',
        ];
    }
}
