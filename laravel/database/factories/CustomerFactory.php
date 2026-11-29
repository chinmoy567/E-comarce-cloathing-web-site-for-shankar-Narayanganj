<?php

namespace Database\Factories;

use App\Enums\AccountType;
use App\Models\Customer;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Customer> */
class CustomerFactory extends Factory
{
    protected $model = Customer::class;

    public function definition(): array
    {
        return [
            'account_type' => AccountType::GUEST,
            'full_name' => fake()->name(),
            'phone_number' => fake()->unique()->numerify('01'.fake()->numberBetween(3, 9).'########'),
            'email' => null,
            'division' => 'Dhaka',
            'district' => 'Dhaka',
            'area_unit_type' => 'THANA',
            'area_unit_name' => 'Gulshan',
            'ward_unit_type' => 'WARD',
            'ward_unit_name' => 'Ward 19',
            'detailed_address' => 'House 1, Road 2',
            'postal_code' => '1212',
        ];
    }

    public function registered(): static
    {
        return $this->state(['account_type' => AccountType::REGISTERED]);
    }
}
