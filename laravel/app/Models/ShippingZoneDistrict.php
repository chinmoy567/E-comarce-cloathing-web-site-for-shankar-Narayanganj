<?php

namespace App\Models;

use Database\Factories\ShippingZoneDistrictFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Maps a district (optionally metro-only) to a zone. The table has no primary
 * key, as in the legacy schema: rows are inserted and read through this model,
 * and changed only through the query builder by the shipping admin service.
 */
class ShippingZoneDistrict extends Model
{
    /** @use HasFactory<ShippingZoneDistrictFactory> */
    use HasFactory;

    protected $table = 'shipping_zone_districts';

    protected $primaryKey = null;

    public $incrementing = false;

    public $timestamps = false;

    protected $dateFormat = 'Y-m-d H:i:s.u';

    /** Generated columns are computed by MySQL; status columns change only through their service. */
    protected $guarded = ['district_key'];

    protected function casts(): array
    {
        return [
            'metro_only' => 'boolean',
        ];
    }

    public function zone(): BelongsTo
    {
        return $this->belongsTo(ShippingZone::class, 'zone_id');
    }
}
