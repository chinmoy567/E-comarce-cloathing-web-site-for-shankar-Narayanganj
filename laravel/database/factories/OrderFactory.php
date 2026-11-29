<?php

namespace Database\Factories;

use App\Enums\AreaUnitType;
use App\Enums\OrderStatus;
use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Enums\WardUnitType;
use App\Models\Customer;
use App\Models\Order;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Order> */
class OrderFactory extends Factory
{
    protected $model = Order::class;

    public function definition(): array
    {
        return [
            'order_number' => strtoupper(fake()->unique()->bothify('??####')),
            'customer_id' => Customer::factory(),
            'payment_method' => PaymentMethod::BKASH,
            'order_status' => OrderStatus::PENDING_CONFIRMATION,
            'payment_status' => PaymentStatus::PENDING_VERIFICATION,
            'subtotal' => '1000.00',
            'shipping_amount' => '60.00',
            'total_amount' => '1060.00',
            'full_name' => fake()->name(),
            'phone_number' => fake()->numerify('017########'),
            'division' => 'Dhaka',
            'district' => 'Dhaka',
            'area_unit_type' => AreaUnitType::THANA,
            'area_unit_name' => 'Gulshan',
            'ward_unit_type' => WardUnitType::WARD,
            'ward_unit_name' => 'Ward 19',
            'detailed_address' => 'House 1, Road 2',
        ];
    }

    public function cod(): static
    {
        return $this->state([
            'payment_method' => PaymentMethod::COD,
            'order_status' => OrderStatus::COD_VERIFICATION_PENDING,
            'payment_status' => PaymentStatus::PENDING_COLLECTION,
        ]);
    }
}
