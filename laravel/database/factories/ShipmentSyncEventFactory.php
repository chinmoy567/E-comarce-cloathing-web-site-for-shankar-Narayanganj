<?php

namespace Database\Factories;

use App\Enums\ShipmentStatus;
use App\Enums\SyncSkipReason;
use App\Enums\SyncSource;
use App\Models\Shipment;
use App\Models\ShipmentSyncEvent;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/** @extends Factory<ShipmentSyncEvent> */
class ShipmentSyncEventFactory extends Factory
{
    protected $model = ShipmentSyncEvent::class;

    public function definition(): array
    {
        return [
            'shipment_id' => Shipment::factory(),
            'courier_code' => 'PATHAO',
            'source' => SyncSource::WEBHOOK,
            'reported_status' => ShipmentStatus::IN_TRANSIT,
            'dedupe_key' => Str::random(24),
            'applied' => true,
        ];
    }

    public function skipped(SyncSkipReason $reason = SyncSkipReason::DUPLICATE): static
    {
        return $this->state(['applied' => false, 'skip_reason' => $reason]);
    }
}
