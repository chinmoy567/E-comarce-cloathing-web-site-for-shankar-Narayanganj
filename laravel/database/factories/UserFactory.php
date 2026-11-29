<?php

namespace Database\Factories;

use App\Enums\UserRole;
use App\Models\Customer;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Facades\Hash;

/**
 * Test accounts only. Default state is a Manager; use ->admin() or ->customer().
 * The fixture password is hashed once per process (BCRYPT_ROUNDS=4 in tests).
 *
 * @extends Factory<User>
 */
class UserFactory extends Factory
{
    protected $model = User::class;

    public const PASSWORD = 'Test-Password-123';

    private static ?string $hash = null;

    public function definition(): array
    {
        return [
            'role' => UserRole::MANAGER,
            'user_identifier' => 'mgr_'.fake()->unique()->numerify('######'),
            'password_hash' => self::$hash ??= Hash::make(self::PASSWORD),
        ];
    }

    public function admin(): static
    {
        return $this->state(fn () => [
            'role' => UserRole::ADMIN,
            'user_identifier' => 'admin_'.fake()->unique()->numerify('######'),
        ]);
    }

    /** A registered customer login bound to a new REGISTERED customer row with the same phone. */
    public function customer(): static
    {
        return $this->state(function () {
            $customer = Customer::factory()->registered()->create();

            return [
                'role' => UserRole::CUSTOMER,
                'user_identifier' => null,
                'phone_number' => $customer->phone_number,
                'customer_id' => $customer->id,
            ];
        });
    }

    public function inactive(): static
    {
        return $this->state(['is_active' => false]);
    }
}
