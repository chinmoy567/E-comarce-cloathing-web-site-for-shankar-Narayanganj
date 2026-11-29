<?php

namespace App\Models;

use App\Services\Storage\StorageService;
use Database\Factories\ProductImageFactory;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A product image. storage_path is the public URL; storage_object_id links the
 * stored file. At most one primary image per product (primary_product_id key).
 */
class ProductImage extends Model
{
    /** @use HasFactory<ProductImageFactory> */
    use HasFactory, HasUuids;

    protected $table = 'product_images';

    public const UPDATED_AT = null;

    protected $dateFormat = 'Y-m-d H:i:s.u';

    /** Generated columns are computed by MySQL; status columns change only through their service. */
    protected $guarded = ['id', 'primary_product_id'];

    protected function casts(): array
    {
        return [
            'is_primary' => 'boolean',
            'created_at' => 'immutable_datetime',
        ];
    }

    /** The browser URL. New rows hold a disk path; imported rows may hold a full URL. */
    public function url(): string
    {
        $path = (string) $this->storage_path;

        return str_starts_with($path, 'http') || str_starts_with($path, '/') ? $path : StorageService::urlForPath($path);
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class, 'product_id');
    }

    public function storageObject(): BelongsTo
    {
        return $this->belongsTo(StorageObject::class, 'storage_object_id');
    }
}
