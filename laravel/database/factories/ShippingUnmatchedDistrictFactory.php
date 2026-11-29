<?php

namespace Database\Factories;

use App\Models\ShippingUnmatchedDistrict;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/** @extends Factory<ShippingUnmatchedDistrict> */
class ShippingUnmatchedDistrictFactory extends Factory
{
    protected $model = ShippingUnmatchedDistrict::class;

    public function definition(): array
    {
        return [
            'district_key' => Str::lower($district = fake()->unique()->city()),
            'district_text' => $district,
            'occurrences' => 1,
        ];
    }
}
