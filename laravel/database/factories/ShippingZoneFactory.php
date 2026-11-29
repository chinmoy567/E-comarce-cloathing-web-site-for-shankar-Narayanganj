<?php

namespace Database\Factories;

use App\Models\ShippingZone;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<ShippingZone> */
class ShippingZoneFactory extends Factory
{
    protected $model = ShippingZone::class;

    public function definition(): array
    {
        return [
            'code' => strtoupper(fake()->unique()->bothify('ZONE_####')),
            'name' => 'Test zone',
            'is_default' => false,
            'sort_order' => 10,
        ];
    }
}
