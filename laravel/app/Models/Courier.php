<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A courier in the data-driven registry (04-courier §4.9). Seeded by
 * CourierSeeder; credentials live in .env, never here.
 */
class Courier extends Model
{
    protected $table = 'couriers';

    protected $primaryKey = 'code';

    protected $keyType = 'string';

    public $incrementing = false;

    protected $dateFormat = 'Y-m-d H:i:s.u';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'is_enabled' => 'boolean',
            'supports_cancel' => 'boolean',
            'supports_tracking' => 'boolean',
            'supports_reference_lookup' => 'boolean',
            'config' => 'array',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    public function shipments(): HasMany
    {
        return $this->hasMany(Shipment::class, 'courier', 'code');
    }
}
