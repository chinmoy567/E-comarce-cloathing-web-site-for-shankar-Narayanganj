<?php

namespace Database\Seeders;

use App\Enums\CmsStatus;
use App\Enums\SectionType;
use App\Models\HomepageSection;
use Illuminate\Database\Seeder;

/**
 * The first homepage (spec 17 assumption 7): a hero, a category grid and a featured list, created as ordinary section
 * data, so the homepage is not empty on first deploy. Idempotent: it does nothing once any section exists, so it never
 * overwrites what the client built.
 */
class HomepageSeeder extends Seeder
{
    public function run(): void
    {
        if (HomepageSection::query()->exists()) {
            return;
        }

        $name = config('site.name');
        $rows = [
            [SectionType::HERO, ['title' => "Welcome to {$name}", 'subtitle' => 'Clothing and fashion, delivered across Bangladesh.', 'cta_label' => 'Shop now', 'cta_url' => '/products'], ['overlayPosition' => 'left']],
            [SectionType::CATEGORY_GRID, ['title' => 'Shop by category'], ['mode' => 'ALL_ACTIVE_TOP_LEVEL', 'columns' => 4]],
            [SectionType::PRODUCT_CAROUSEL, ['title' => 'Featured products', 'cta_label' => 'View all', 'cta_url' => '/products'], ['mode' => 'AUTOMATIC', 'rule' => 'FEATURED', 'limit' => 8]],
        ];

        foreach ($rows as $order => [$type, $fields, $config]) {
            HomepageSection::query()->create($fields + [
                'section_type' => $type, 'display_order' => $order, 'status' => CmsStatus::ACTIVE, 'content_config' => $config,
            ]);
        }
    }
}
