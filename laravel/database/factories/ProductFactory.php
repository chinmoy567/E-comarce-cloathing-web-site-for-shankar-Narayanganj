<?php

namespace Database\Factories;

use App\Enums\ProductStatus;
use App\Models\Category;
use App\Models\Product;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/** @extends Factory<Product> */
class ProductFactory extends Factory
{
    protected $model = Product::class;

    public function definition(): array
    {
        return [
            'category_id' => Category::factory(),
            'name' => $name = ucfirst(fake()->unique()->words(3, true)),
            'slug' => Str::slug($name).'-'.Str::lower(Str::random(6)),
            'base_price' => '1200.00',
            'status' => ProductStatus::ACTIVE,
            'is_featured' => false,
        ];
    }
}
