<?php

namespace App\Models;

use App\Enums\ShipmentStatus;
use App\Enums\SyncSkipReason;
use App\Enums\SyncSource;
use Database\Factories\ShipmentSyncEventFactory;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One inbound courier update (webhook or poll) and its outcome (spec 15).
 */
class ShipmentSyncEvent extends Model
{
    /** @use HasFactory<ShipmentSyncEventFactory> */
    use HasFactory, HasUuids;

    protected $table = 'shipment_sync_events';

    public const UPDATED_AT = null;

    protected $dateFormat = 'Y-m-d H:i:s.u';

    /** Generated columns are computed by MySQL; status columns change only through their service. */
    protected $guarded = ['id', 'applied_dedupe_key'];

    protected function casts(): array
    {
        return [
            'source' => SyncSource::class,
            'reported_status' => ShipmentStatus::class,
            'occurred_at' => 'immutable_datetime',
            'applied' => 'boolean',
            'skip_reason' => SyncSkipReason::class,
            'created_at' => 'immutable_datetime',
        ];
    }

    public function shipment(): BelongsTo
    {
        return $this->belongsTo(Shipment::class, 'shipment_id');
    }
}
