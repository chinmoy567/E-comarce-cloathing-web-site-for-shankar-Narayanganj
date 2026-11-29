<?php

namespace Database\Factories;

use App\Enums\CmsStatus;
use App\Models\Campaign;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/** @extends Factory<Campaign> */
class CampaignFactory extends Factory
{
    protected $model = Campaign::class;

    public function definition(): array
    {
        return [
            'name' => $name = ucfirst(fake()->unique()->words(2, true)),
            'slug' => Str::slug($name).'-'.Str::lower(Str::random(6)),
            'status' => CmsStatus::ACTIVE,
        ];
    }
}
