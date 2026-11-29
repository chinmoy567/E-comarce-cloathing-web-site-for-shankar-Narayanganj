<?php

namespace Database\Factories;

use App\Enums\CmsStatus;
use App\Enums\SectionType;
use App\Models\HomepageSection;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<HomepageSection> */
class HomepageSectionFactory extends Factory
{
    protected $model = HomepageSection::class;

    public function definition(): array
    {
        return [
            'section_type' => SectionType::HERO,
            'title' => 'New season',
            'display_order' => fake()->unique()->numberBetween(0, 10000),
            'status' => CmsStatus::DRAFT,
            'content_config' => [],
        ];
    }
}
