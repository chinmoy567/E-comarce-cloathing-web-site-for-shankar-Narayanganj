<?php

namespace App\Models;

use App\Enums\ProductStatus;
use App\Services\Storage\StorageService;
use Database\Factories\ProductFactory;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A catalogue product (spec 05). Stock lives on its variants; OUT_OF_STOCK is derived, never stored.
 */
class Product extends Model
{
    /** @use HasFactory<ProductFactory> */
    use HasFactory, HasUuids;

    protected $table = 'products';

    protected $dateFormat = 'Y-m-d H:i:s.u';

    protected $guarded = ['id'];

    protected static function booted(): void
    {
        // Deleting the product removes its stored image files too (spec 06): no orphans.
        static::deleting(fn (self $model) => app(StorageService::class)->deleteOwnedBy('product', $model->id));
    }

    protected function casts(): array
    {
        return [
            'status' => ProductStatus::class,
            'base_price' => 'decimal:2',
            'compare_at_price' => 'decimal:2',
            'is_featured' => 'boolean',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class, 'category_id');
    }

    public function variants(): HasMany
    {
        return $this->hasMany(ProductVariant::class, 'product_id');
    }

    public function images(): HasMany
    {
        return $this->hasMany(ProductImage::class, 'product_id');
    }

    /**
     * Units on hand across active variants (§5.1: stock is a variant matter). Uses the
     * `active_stock` aggregate when the list query loaded it, otherwise the loaded variants.
     */
    public function totalStock(): int
    {
        if (array_key_exists('active_stock', $this->attributes)) {
            return (int) $this->attributes['active_stock'];
        }

        return (int) $this->variants->where('is_active', true)->sum('stock_quantity');
    }

    /** Derived from stock, never stored (§5.1): no out_of_stock column exists. */
    public function isOutOfStock(): bool
    {
        return $this->totalStock() === 0;
    }
}
