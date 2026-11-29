<?php

namespace App\Models;

use App\Enums\CmsStatus;
use App\Enums\SectionType;
use Database\Factories\HomepageSectionFactory;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use LogicException;

/**
 * A homepage section (spec 17). section_type is immutable after creation: the
 * updating guard below replaces the legacy database trigger (spec 23 §4.4).
 */
class HomepageSection extends Model
{
    /** @use HasFactory<HomepageSectionFactory> */
    use HasFactory, HasUuids;

    protected $table = 'homepage_sections';

    protected $dateFormat = 'Y-m-d H:i:s.u';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'section_type' => SectionType::class,
            'status' => CmsStatus::class,
            'starts_at' => 'immutable_datetime',
            'ends_at' => 'immutable_datetime',
            'content_config' => 'array',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    protected static function booted(): void
    {
        // §13.4: the type is chosen once. A changed type would silently reinterpret
        // content_config, so the write is refused rather than ignored.
        static::updating(function (HomepageSection $section) {
            if ($section->isDirty('section_type')) {
                throw new LogicException('section_type is immutable after creation.');
            }
        });
    }

    public function campaign(): BelongsTo
    {
        return $this->belongsTo(Campaign::class, 'campaign_id');
    }

    public function products(): BelongsToMany
    {
        return $this->belongsToMany(Product::class, 'homepage_section_products', 'section_id', 'product_id')
            ->withPivot('display_order')->orderByPivot('display_order');
    }

    public function categories(): BelongsToMany
    {
        return $this->belongsToMany(Category::class, 'homepage_section_categories', 'section_id', 'category_id')
            ->withPivot('display_order')->orderByPivot('display_order');
    }
}
