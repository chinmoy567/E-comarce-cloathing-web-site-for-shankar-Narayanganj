<?php

namespace App\Models;

use App\Enums\CourierOperation;
use Database\Factories\CourierRequestFactory;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Audit of one provider call. No customer data: only a digest of the payload.
 */
class CourierRequest extends Model
{
    /** @use HasFactory<CourierRequestFactory> */
    use HasFactory, HasUuids;

    protected $table = 'courier_requests';

    public const UPDATED_AT = null;

    protected $dateFormat = 'Y-m-d H:i:s.u';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'operation' => CourierOperation::class,
            'succeeded' => 'boolean',
            'created_at' => 'immutable_datetime',
        ];
    }

    public function shipment(): BelongsTo
    {
        return $this->belongsTo(Shipment::class, 'shipment_id');
    }
}
