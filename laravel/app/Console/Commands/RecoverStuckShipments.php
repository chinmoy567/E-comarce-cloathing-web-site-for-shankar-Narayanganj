<?php

namespace App\Console\Commands;

use App\Services\Courier\ShipmentService;
use Illuminate\Console\Command;

/**
 * Spec 14, 04-courier §4.11: a shipment still CREATING past SHIPMENT_CREATING_TIMEOUT_MINUTES means a request died
 * mid-call. It moves to CREATION_FAILED with the outcome marked UNKNOWN, so the panel unlocks but a retry still demands a
 * check for an existing parcel. Scheduled every five minutes; never run inside a web request.
 */
class RecoverStuckShipments extends Command
{
    protected $signature = 'shipments:recover-stuck {--limit=50 : The most rows to recover in one run}';

    protected $description = 'Unlock shipments left in CREATING by an interrupted request (outcome unknown).';

    public function handle(ShipmentService $shipments): int
    {
        $count = $shipments->recoverStuckCreations(max(1, (int) $this->option('limit')));
        $this->components->info("Recovered {$count} interrupted shipment creation(s).");

        return self::SUCCESS;
    }
}
