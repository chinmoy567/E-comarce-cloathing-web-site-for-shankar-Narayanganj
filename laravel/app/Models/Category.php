<?php

namespace App\Models;

use App\Enums\ProductStatus;
use App\Services\Storage\StorageService;
use Database\Factories\CategoryFactory;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A category or subcategory (two levels, enforced by the catalogue service). Spec 05.
 */
class Category extends Model
{
    /** @use HasFactory<CategoryFactory> */
    use HasFactory, HasUuids;

    protected $table = 'categories';

    protected $dateFormat = 'Y-m-d H:i:s.u';

    protected $guarded = ['id'];

    protected static function booted(): void
    {
        // Deleting the category removes its stored image files too (spec 06): no orphans.
        static::deleting(fn (self $model) => app(StorageService::class)->deleteOwnedBy('category', $model->id));
    }

    protected function casts(): array
    {
        return [
            'status' => ProductStatus::class,
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    public function parent(): BelongsTo
    {
        return $this->belongsTo(Category::class, 'parent_id');
    }

    public function children(): HasMany
    {
        return $this->hasMany(Category::class, 'parent_id');
    }

    public function products(): HasMany
    {
        return $this->hasMany(Product::class, 'category_id');
    }
}
