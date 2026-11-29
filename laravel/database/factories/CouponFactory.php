<?php

namespace Database\Factories;

use App\Enums\CouponStatus;
use App\Enums\CustomerEligibility;
use App\Enums\DiscountType;
use App\Enums\ProductEligibility;
use App\Models\Coupon;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Coupon> */
class CouponFactory extends Factory
{
    protected $model = Coupon::class;

    public function definition(): array
    {
        return [
            'code' => strtoupper(fake()->unique()->bothify('SAVE##??')),
            'name' => 'Test coupon',
            'discount_type' => DiscountType::PERCENTAGE,
            'discount_value' => '10.00',
            'starts_at' => now()->subDay(),
            'expires_at' => now()->addMonth(),
            'customer_eligibility' => CustomerEligibility::ALL_CUSTOMERS,
            'product_eligibility' => ProductEligibility::ALL_PRODUCTS,
            'status' => CouponStatus::ACTIVE,
            'is_archived' => false,
        ];
    }

    public function fixedAmount(string $amount = '100.00'): static
    {
        return $this->state(['discount_type' => DiscountType::FIXED_AMOUNT, 'discount_value' => $amount]);
    }
}
