<?php

namespace App\Services\Courier\Data;

use App\Enums\ShipmentStatus;
use App\Enums\SyncSource;

/** One inbound courier status report, already normalized (spec 15). A null status is a report that needs a person. */
final readonly class CourierStatusUpdate
{
    public function __construct(
        public string $courierCode,
        public string $courierOrderId,
        public ?ShipmentStatus $status,
        public SyncSource $source,
        public ?string $providerEventId = null,
        public ?string $occurredAt = null,
        public ?string $attention = null,
    ) {}
}
