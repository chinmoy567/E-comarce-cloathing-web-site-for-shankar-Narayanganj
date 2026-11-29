<?php

namespace Database\Factories;

use App\Enums\ProductStatus;
use App\Models\Category;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/** @extends Factory<Category> */
class CategoryFactory extends Factory
{
    protected $model = Category::class;

    public function definition(): array
    {
        return [
            'name' => $name = ucfirst(fake()->unique()->words(2, true)),
            'slug' => Str::slug($name).'-'.Str::lower(Str::random(6)),
            'display_order' => 0,
            'status' => ProductStatus::ACTIVE,
        ];
    }
}
