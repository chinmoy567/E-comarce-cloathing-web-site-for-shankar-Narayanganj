<?php

namespace Database\Factories;

use App\Enums\ActorType;
use App\Enums\StatusField;
use App\Models\Order;
use App\Models\OrderStatusHistory;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<OrderStatusHistory> */
class OrderStatusHistoryFactory extends Factory
{
    protected $model = OrderStatusHistory::class;

    public function definition(): array
    {
        return [
            'order_id' => Order::factory(),
            'status_field' => StatusField::ORDER_STATUS,
            'previous_status' => null,
            'new_status' => 'PENDING_CONFIRMATION',
            'actor_type' => ActorType::SYSTEM,
        ];
    }
}
