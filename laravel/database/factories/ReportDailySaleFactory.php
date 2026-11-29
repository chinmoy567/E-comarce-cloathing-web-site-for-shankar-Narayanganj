<?php

namespace Database\Factories;

use App\Models\ReportDailySale;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<ReportDailySale> */
class ReportDailySaleFactory extends Factory
{
    protected $model = ReportDailySale::class;

    public function definition(): array
    {
        return [
            'day' => fake()->unique()->dateTimeBetween('-2 years')->format('Y-m-d'),
            'orders_placed' => 3,
            'gross_subtotal' => '3000.00',
            'net_revenue' => '3000.00',
        ];
    }
}
