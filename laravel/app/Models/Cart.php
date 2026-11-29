<?php

namespace App\Models;

use App\Enums\CartStatus;
use Database\Factories\CartFactory;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A server-side cart (spec 09), owned by an anonymous token or a customer.
 * CartService enforces that it always has one of the two (no CHECK in MySQL).
 */
class Cart extends Model
{
    /** @use HasFactory<CartFactory> */
    use HasFactory, HasUuids;

    protected $table = 'carts';

    protected $dateFormat = 'Y-m-d H:i:s.u';

    /** Generated columns are computed by MySQL; status columns change only through their service. */
    protected $guarded = ['id', 'active_customer_id'];

    protected $hidden = ['token_hash'];

    protected function casts(): array
    {
        return [
            'status' => CartStatus::class,
            'last_activity_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class, 'customer_id');
    }

    public function items(): HasMany
    {
        return $this->hasMany(CartItem::class, 'cart_id');
    }
}
