<?php

namespace Database\Factories;

use App\Enums\MetaEventStatus;
use App\Models\MetaEventLog;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/** @extends Factory<MetaEventLog> */
class MetaEventLogFactory extends Factory
{
    protected $model = MetaEventLog::class;

    public function definition(): array
    {
        return [
            'event_id' => (string) Str::uuid(),
            'event_name' => 'PageView',
            'channel' => 'server',
            'status' => MetaEventStatus::SENT,
            'http_status' => 200,
        ];
    }
}
