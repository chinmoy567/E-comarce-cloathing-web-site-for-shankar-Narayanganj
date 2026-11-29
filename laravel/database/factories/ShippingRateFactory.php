<?php

namespace Database\Factories;

use App\Enums\ShippingStrategy;
use App\Models\ShippingRate;
use App\Models\ShippingZone;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<ShippingRate> */
class ShippingRateFactory extends Factory
{
    protected $model = ShippingRate::class;

    public function definition(): array
    {
        return [
            'zone_id' => ShippingZone::factory(),
            'strategy' => ShippingStrategy::FLAT,
            'flat_amount' => '80.00',
        ];
    }
}
