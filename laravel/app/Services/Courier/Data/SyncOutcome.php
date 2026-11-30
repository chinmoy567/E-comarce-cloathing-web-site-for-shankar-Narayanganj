<?php

namespace App\Services\Courier\Data;

use App\Enums\ShipmentStatus;
use App\Enums\SyncSkipReason;

final readonly class SyncOutcome
{
    public function __construct(
        public bool $applied,
        public ?SyncSkipReason $skipReason,
        public ?string $shipmentId,
        public ?ShipmentStatus $status,
    ) {}
}
