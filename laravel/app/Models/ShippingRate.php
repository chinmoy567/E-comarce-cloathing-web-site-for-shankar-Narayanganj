<?php

namespace App\Models;

use App\Enums\ShippingStrategy;
use Database\Factories\ShippingRateFactory;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A zone's rate. Append-only: a change is a newer effective_from row (spec 21).
 */
class ShippingRate extends Model
{
    /** @use HasFactory<ShippingRateFactory> */
    use HasFactory, HasUuids;

    protected $table = 'shipping_rates';

    public const UPDATED_AT = null;

    protected $dateFormat = 'Y-m-d H:i:s.u';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'strategy' => ShippingStrategy::class,
            'flat_amount' => 'decimal:2',
            'free_over_amount' => 'decimal:2',
            'effective_from' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
        ];
    }

    public function zone(): BelongsTo
    {
        return $this->belongsTo(ShippingZone::class, 'zone_id');
    }
}
