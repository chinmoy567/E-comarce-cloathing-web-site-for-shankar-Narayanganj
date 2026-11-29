<?php

namespace App\Models;

use App\Enums\AreaUnitType;
use App\Enums\DiscountType;
use App\Enums\OrderStatus;
use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Enums\WardUnitType;
use Database\Factories\OrderFactory;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * An order (specs 11 to 13). The two status columns here (and the shipment's)
 * are written only by OrderStateMachine: they are not mass assignable, and the
 * database trigger (or the Step 15 fallback guard) refuses any other status write.
 */
class Order extends Model
{
    /** @use HasFactory<OrderFactory> */
    use HasFactory, HasUuids;

    protected $table = 'orders';

    protected $dateFormat = 'Y-m-d H:i:s.u';

    /** Generated columns are computed by MySQL; status columns change only through their service. */
    protected $guarded = ['id', 'order_status', 'payment_status'];

    protected function casts(): array
    {
        return [
            'payment_method' => PaymentMethod::class,
            'order_status' => OrderStatus::class,
            'payment_status' => PaymentStatus::class,
            'subtotal' => 'decimal:2',
            'shipping_amount' => 'decimal:2',
            'discount_amount' => 'decimal:2',
            'total_amount' => 'decimal:2',
            'eligible_subtotal' => 'decimal:2',
            'discount_type' => DiscountType::class,
            'area_unit_type' => AreaUnitType::class,
            'ward_unit_type' => WardUnitType::class,
            'last_payment_rejected_at' => 'immutable_datetime',
            'cancelled_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class, 'customer_id');
    }

    public function coupon(): BelongsTo
    {
        return $this->belongsTo(Coupon::class, 'coupon_id');
    }

    public function items(): HasMany
    {
        return $this->hasMany(OrderItem::class, 'order_id');
    }

    public function shipment(): HasOne
    {
        return $this->hasOne(Shipment::class, 'order_id');
    }

    public function statusHistory(): HasMany
    {
        return $this->hasMany(OrderStatusHistory::class, 'order_id');
    }

    public function paymentProof(): BelongsTo
    {
        return $this->belongsTo(StorageObject::class, 'payment_proof_object_id');
    }
}
