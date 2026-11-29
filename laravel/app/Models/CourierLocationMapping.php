<?php

namespace App\Models;

use App\Enums\GeoLevel;
use Database\Factories\CourierLocationMappingFactory;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * Maps one internal geography row to a courier's own location id. geo_id is
 * polymorphic over the three geo tables (no FK); the service checks it exists.
 */
class CourierLocationMapping extends Model
{
    /** @use HasFactory<CourierLocationMappingFactory> */
    use HasFactory, HasUuids;

    protected $table = 'courier_location_mappings';

    protected $dateFormat = 'Y-m-d H:i:s.u';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'geo_level' => GeoLevel::class,
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
