<?php

namespace Database\Factories;

use App\Models\ProductAttribute;
use App\Models\ProductAttributeValue;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<ProductAttributeValue> */
class ProductAttributeValueFactory extends Factory
{
    protected $model = ProductAttributeValue::class;

    public function definition(): array
    {
        return [
            'attribute_id' => ProductAttribute::factory(),
            'value' => fake()->unique()->bothify('??-##'),
            'display_order' => 0,
        ];
    }
}
