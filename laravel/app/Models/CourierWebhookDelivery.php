<?php

namespace App\Models;

use Database\Factories\CourierWebhookDeliveryFactory;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * Receipt of one courier webhook: a digest only, never the body (it has customer data).
 */
class CourierWebhookDelivery extends Model
{
    /** @use HasFactory<CourierWebhookDeliveryFactory> */
    use HasFactory, HasUuids;

    protected $table = 'courier_webhook_deliveries';

    public const CREATED_AT = 'received_at';

    public const UPDATED_AT = null;

    protected $dateFormat = 'Y-m-d H:i:s.u';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'signature_valid' => 'boolean',
            'received_at' => 'immutable_datetime',
        ];
    }
}
