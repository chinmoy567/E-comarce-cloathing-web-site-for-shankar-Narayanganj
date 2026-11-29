<?php

namespace App\Models;

use App\Enums\CmsStatus;
use Database\Factories\CampaignFactory;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A homepage campaign (spec 17). SCHEDULED / EXPIRED are computed, never stored.
 */
class Campaign extends Model
{
    /** @use HasFactory<CampaignFactory> */
    use HasFactory, HasUuids;

    protected $table = 'campaigns';

    protected $dateFormat = 'Y-m-d H:i:s.u';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'status' => CmsStatus::class,
            'starts_at' => 'immutable_datetime',
            'ends_at' => 'immutable_datetime',
            'hero_content' => 'array',
            'visual_theme' => 'array',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    public function sections(): HasMany
    {
        return $this->hasMany(HomepageSection::class, 'campaign_id');
    }

    public function products(): BelongsToMany
    {
        return $this->belongsToMany(Product::class, 'campaign_products', 'campaign_id', 'product_id')
            ->withPivot('display_order')->orderByPivot('display_order');
    }

    public function categories(): BelongsToMany
    {
        return $this->belongsToMany(Category::class, 'campaign_categories', 'campaign_id', 'category_id')
            ->withPivot('display_order')->orderByPivot('display_order');
    }
}
