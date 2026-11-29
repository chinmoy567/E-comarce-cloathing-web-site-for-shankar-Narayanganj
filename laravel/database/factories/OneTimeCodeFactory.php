<?php

namespace Database\Factories;

use App\Enums\OtpPurpose;
use App\Models\OneTimeCode;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<OneTimeCode> */
class OneTimeCodeFactory extends Factory
{
    protected $model = OneTimeCode::class;

    public function definition(): array
    {
        return [
            'purpose' => OtpPurpose::PASSWORD_RESET,
            'user_id' => User::factory(),
            'destination_hash' => hash('sha256', fake()->unique()->safeEmail()),
            'code_hash' => hash('sha256', (string) fake()->numberBetween(100000, 999999)),
            'expires_at' => now()->addMinutes(10),
            'attempt_count' => 0,
        ];
    }
}
