<?php

namespace Database\Factories;

use App\Models\CourierWebhookDelivery;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/** @extends Factory<CourierWebhookDelivery> */
class CourierWebhookDeliveryFactory extends Factory
{
    protected $model = CourierWebhookDelivery::class;

    public function definition(): array
    {
        return [
            'courier_code' => 'STEADFAST',
            'signature_valid' => true,
            'payload_digest' => hash('sha256', Str::random(32)),
            'http_status_returned' => 200,
        ];
    }
}
