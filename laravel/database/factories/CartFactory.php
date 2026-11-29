<?php

namespace Database\Factories;

use App\Enums\CartStatus;
use App\Models\Cart;
use App\Models\Customer;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/** @extends Factory<Cart> */
class CartFactory extends Factory
{
    protected $model = Cart::class;

    public function definition(): array
    {
        return [
            'token_hash' => hash('sha256', Str::random(40)),
            'status' => CartStatus::ACTIVE,
        ];
    }

    /** A cart owned by a customer instead of an anonymous token. */
    public function forCustomer(?Customer $customer = null): static
    {
        return $this->state(['customer_id' => $customer?->id ?? Customer::factory(), 'token_hash' => null]);
    }
}
