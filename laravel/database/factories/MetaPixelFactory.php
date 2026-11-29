<?php

namespace Database\Factories;

use App\Models\MetaPixel;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/** @extends Factory<MetaPixel> */
class MetaPixelFactory extends Factory
{
    protected $model = MetaPixel::class;

    public function definition(): array
    {
        return [
            'label' => 'Main pixel',
            'pixel_id' => fake()->unique()->numerify('##############'),
            'access_token_ciphertext' => 'EAAB'.Str::random(40),
            'is_enabled' => true,
        ];
    }
}
