<?php

namespace App\Models;

use Database\Factories\ShippingUnmatchedDistrictFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * A district that fell through to the default zone, counted so a misspelling
 * becomes a visible data problem (spec 21).
 */
class ShippingUnmatchedDistrict extends Model
{
    /** @use HasFactory<ShippingUnmatchedDistrictFactory> */
    use HasFactory;

    protected $table = 'shipping_unmatched_districts';

    protected $primaryKey = 'district_key';

    protected $keyType = 'string';

    public $incrementing = false;

    public $timestamps = false;

    protected $dateFormat = 'Y-m-d H:i:s.u';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'first_seen_at' => 'immutable_datetime',
            'last_seen_at' => 'immutable_datetime',
        ];
    }
}
