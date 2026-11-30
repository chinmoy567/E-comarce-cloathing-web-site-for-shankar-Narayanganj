<?php

namespace App\Contracts;

use App\Models\Shipment;
use App\Services\Orders\CourierCancellation;

/**
 * What the state machine needs from the courier layer (07-order-state-machine 5.21.7): cancel a parcel that
 * already exists at the courier. Spec 14 binds the real implementation; until then the state machine fails closed.
 */
interface CourierCancellationPort
{
    /** Must not throw for a refusal: return CourierCancellation::failed(). */
    public function cancel(Shipment $shipment): CourierCancellation;
}
