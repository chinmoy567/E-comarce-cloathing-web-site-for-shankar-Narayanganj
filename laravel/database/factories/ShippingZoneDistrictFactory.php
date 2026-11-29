<?php

namespace Database\Factories;

use App\Models\ShippingZone;
use App\Models\ShippingZoneDistrict;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<ShippingZoneDistrict> */
class ShippingZoneDistrictFactory extends Factory
{
    protected $model = ShippingZoneDistrict::class;

    public function definition(): array
    {
        return [
            'zone_id' => ShippingZone::factory(),
            'district' => fake()->unique()->city(),
            'metro_only' => false,
        ];
    }
}
