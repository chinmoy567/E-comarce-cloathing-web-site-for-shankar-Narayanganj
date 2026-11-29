<?php

namespace Database\Factories;

use App\Enums\AttributeType;
use App\Models\ProductAttribute;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<ProductAttribute> */
class ProductAttributeFactory extends Factory
{
    protected $model = ProductAttribute::class;

    public function definition(): array
    {
        return [
            'type' => AttributeType::SIZE,
            'name' => fake()->unique()->word(),
            'display_order' => 0,
        ];
    }
}
