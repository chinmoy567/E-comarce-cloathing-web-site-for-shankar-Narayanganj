<?php

namespace Database\Factories;

use App\Enums\RiskLevel;
use App\Models\Customer;
use App\Models\CustomerRiskCheck;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<CustomerRiskCheck> */
class CustomerRiskCheckFactory extends Factory
{
    protected $model = CustomerRiskCheck::class;

    public function definition(): array
    {
        return [
            'customer_id' => Customer::factory(),
            'phone_number' => fn (array $attributes) => Customer::find($attributes['customer_id'])->phone_number,
            'provider' => 'bdcourier',
            'risk_score' => '12.50',
            'risk_level' => RiskLevel::LOW,
            'total_orders' => 8,
            'successful_orders' => 7,
            'returned_orders' => 1,
            'raw_result' => ['source' => 'factory'],
        ];
    }
}
