<?php

namespace App\Services\Courier\Data;

/** A created parcel. One identifier only (04-courier §4.5, §4.15). */
final readonly class CourierShipmentResult
{
    public function __construct(
        public string $courierOrderId,
        public ?string $trackingUrl = null,
        public ?string $rawProviderReference = null,
    ) {}
}
