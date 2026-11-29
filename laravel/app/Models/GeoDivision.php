<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * An ADM1 division from the official BBS / OCHA COD-AB dataset. Loaded only by GeographySeeder.
 */
class GeoDivision extends Model
{
    use HasUuids;

    protected $table = 'geo_divisions';

    protected $dateFormat = 'Y-m-d H:i:s.u';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    public function districts(): HasMany
    {
        return $this->hasMany(GeoDistrict::class, 'division_id');
    }
}
