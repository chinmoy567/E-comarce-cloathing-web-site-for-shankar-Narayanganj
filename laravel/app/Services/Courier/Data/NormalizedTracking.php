<?php

namespace App\Services\Courier\Data;

use App\Enums\ShipmentStatus;

/** Tracking in the shared vocabulary. No raw provider field ever crosses the adapter boundary (§4.9). */
final readonly class NormalizedTracking
{
    /**
     * @param  list<array{status: ShipmentStatus, occurred_at: ?string, description: string}>  $events
     * @param  ?string  $deliveryAreaSummary  area only, never the full address (§4.16)
     * @param  ?string  $merchantReference  our order number as the courier holds it, when the provider reports it
     */
    public function __construct(
        public ShipmentStatus $status,
        public array $events = [],
        public ?string $estimatedDeliveryAt = null,
        public ?string $deliveryAreaSummary = null,
        public ?string $merchantReference = null,
    ) {}
}
