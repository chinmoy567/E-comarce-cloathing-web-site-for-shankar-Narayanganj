<?php

namespace Database\Factories;

use App\Enums\CourierOperation;
use App\Models\CourierRequest;
use App\Models\Shipment;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/** @extends Factory<CourierRequest> */
class CourierRequestFactory extends Factory
{
    protected $model = CourierRequest::class;

    public function definition(): array
    {
        return [
            'shipment_id' => Shipment::factory(),
            'courier_code' => 'PATHAO',
            'operation' => CourierOperation::CREATE,
            'request_digest' => hash('sha256', Str::random(32)),
            'http_status' => 200,
            'succeeded' => true,
            'duration_ms' => 150,
        ];
    }
}
