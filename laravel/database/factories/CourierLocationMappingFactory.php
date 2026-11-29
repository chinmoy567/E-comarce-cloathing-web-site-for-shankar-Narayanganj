<?php

namespace Database\Factories;

use App\Enums\GeoLevel;
use App\Models\CourierLocationMapping;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/** @extends Factory<CourierLocationMapping> */
class CourierLocationMappingFactory extends Factory
{
    protected $model = CourierLocationMapping::class;

    public function definition(): array
    {
        return [
            'courier_code' => 'PATHAO',
            'geo_level' => GeoLevel::DISTRICT,
            'geo_id' => (string) Str::uuid(),
            'courier_location_id' => (string) fake()->numberBetween(1, 9999),
        ];
    }
}
