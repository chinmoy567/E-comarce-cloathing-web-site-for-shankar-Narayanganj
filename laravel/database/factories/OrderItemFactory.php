<?php

namespace Database\Factories;

use App\Models\Order;
use App\Models\OrderItem;
use App\Models\ProductVariant;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<OrderItem> */
class OrderItemFactory extends Factory
{
    protected $model = OrderItem::class;

    public function definition(): array
    {
        return [
            'order_id' => Order::factory(),
            'product_variant_id' => ProductVariant::factory(),
            'product_id' => fn (array $attributes) => ProductVariant::find($attributes['product_variant_id'])->product_id,
            'product_name' => 'Test product',
            'unit_price' => '500.00',
            'quantity' => 2,
            'line_total' => '1000.00',
        ];
    }
}
