<?php

namespace App\Services\Courier;

use App\Contracts\CourierCancellationPort;
use App\Enums\ActorType;
use App\Enums\ShipmentStatus;
use App\Models\Courier;
use App\Models\Shipment;
use App\Services\Audit\AuditLogger;
use App\Services\Orders\CourierCancellation;

/**
 * The real CourierCancellationPort (07-order-state-machine §5.21.7). If a shipment is CREATED or later when an order is
 * cancelled, the courier's Cancel Shipment must be called; a courier that cannot cancel BLOCKS the cancellation rather
 * than silently leaving the parcel active (the state machine turns a refusal into 409 COURIER_CANCELLATION_FAILED).
 *
 * Both seeded couriers have supports_cancel = false (neither merchant API has a cancel endpoint), so for them the
 * answer is always a clear "cancel it in the courier panel first".
 */
final class ShipmentCourierCancellation implements CourierCancellationPort
{
    public function __construct(
        private readonly CourierService $couriers,
        private readonly AuditLogger $audit,
    ) {}

    public function cancel(Shipment $shipment): CourierCancellation
    {
        // No parcel exists at the courier, so there is nothing to cancel.
        if (in_array($shipment->shipment_status, [ShipmentStatus::NOT_CREATED, ShipmentStatus::CREATION_FAILED], true)) {
            return CourierCancellation::ok();
        }
        // An in-flight creation may be making a parcel right now; cancelling the order underneath it is unsafe.
        if ($shipment->shipment_status === ShipmentStatus::CREATING) {
            return CourierCancellation::failed('Shipment creation is in progress. Try again once it has finished.');
        }
        if ($shipment->cancelled_with_courier_at !== null) {
            return CourierCancellation::ok();
        }
        if ($shipment->courier === null || $shipment->courier_order_id === null) {
            return CourierCancellation::failed('The shipment has no courier reference to cancel.');
        }

        $courier = Courier::query()->find($shipment->courier);
        if ($courier === null) {
            return CourierCancellation::failed('The shipment courier is no longer registered.');
        }
        if (! $courier->supports_cancel) {
            return CourierCancellation::failed("{$courier->name} does not support cancelling a shipment. Cancel it with the courier directly.");
        }

        try {
            $result = $this->couriers->cancelShipment($courier, $shipment->id, $shipment->courier_order_id);
        } catch (CourierCallException $e) {
            return CourierCancellation::failed($e->getMessage());
        }
        if (! $result->cancelled) {
            return CourierCancellation::failed($result->reason ?? "{$courier->name} refused to cancel the shipment.");
        }

        $shipment->forceFill(['cancelled_with_courier_at' => now()])->save();
        $this->audit->append([
            'entity_type' => 'shipment',
            'entity_id' => $shipment->id,
            'action' => 'shipment_cancelled_with_courier',
            'previous_value' => ['status' => $shipment->shipment_status->value],
            'new_value' => ['courier' => $courier->code],
            'actor_type' => ActorType::SYSTEM,
        ]);

        return CourierCancellation::ok();
    }
}
