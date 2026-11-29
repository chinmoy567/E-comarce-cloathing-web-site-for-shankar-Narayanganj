<?php

namespace App\Models;

use App\Enums\MetaEventStatus;
use Database\Factories\MetaEventLogFactory;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One server-side Meta event send and its outcome (spec 18). Purchase is
 * recorded at most once per order and pixel (purchase_once_key).
 */
class MetaEventLog extends Model
{
    /** @use HasFactory<MetaEventLogFactory> */
    use HasFactory, HasUuids;

    protected $table = 'meta_event_log';

    public const CREATED_AT = 'sent_at';

    public const UPDATED_AT = null;

    protected $dateFormat = 'Y-m-d H:i:s.u';

    /** Generated columns are computed by MySQL; status columns change only through their service. */
    protected $guarded = ['id', 'purchase_once_key'];

    protected function casts(): array
    {
        return [
            'status' => MetaEventStatus::class,
            'value_amount' => 'decimal:2',
            'sent_at' => 'immutable_datetime',
        ];
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class, 'order_id');
    }
}
