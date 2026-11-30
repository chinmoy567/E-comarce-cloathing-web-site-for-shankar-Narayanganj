<?php

namespace App\Services\Courier;

use App\Enums\PermissionKey;
use App\Enums\ShipmentStatus;
use App\Models\Courier;
use App\Models\Order;
use App\Models\Shipment;
use App\Models\User;
use App\Services\Auth\PermissionService;

/**
 * The ShipmentView and CourierOption shapes (spec 14 "Contract additions"), built in ONE place and used both for the
 * Blade render and for the JSON responses, so the two cannot drift. Nothing here carries a credential, a raw provider
 * response or a customer address.
 */
final class ShipmentViewBuilder
{
    public function __construct(
        private readonly PermissionService $permissions,
        private readonly ShipmentService $shipments,
    ) {}

    /** @return list<array{code: string, name: string}> enabled couriers in display order; the list is data (§4.9) */
    public function courierOptions(): array
    {
        return Courier::query()->where('is_enabled', true)->orderBy('display_order')->orderBy('code')->get(['code', 'name'])
            ->map(fn (Courier $c) => ['code' => $c->code, 'name' => $c->name])->all();
    }

    /** @return array<string, mixed> */
    public function build(Order $order, User $actor): array
    {
        $shipment = Shipment::query()->where('order_id', $order->id)->first();

        // An interrupted creation is recovered as soon as anyone looks, not only on the next scheduled sweep.
        if ($shipment?->shipment_status === ShipmentStatus::CREATING && $this->isStale($shipment)) {
            $this->shipments->recoverStuckCreations(5);
            $shipment = Shipment::query()->where('order_id', $order->id)->first();
        }

        $status = $shipment?->shipment_status ?? ShipmentStatus::NOT_CREATED;
        $courier = $shipment?->courier !== null ? Courier::query()->find($shipment->courier) : null;
        $failed = $shipment?->last_error_courier !== null ? Courier::query()->find($shipment->last_error_courier) : null;
        $unknown = $status === ShipmentStatus::CREATION_FAILED && (bool) $shipment?->creation_outcome_unknown;

        return [
            'status' => $status->value,
            'courierCode' => $shipment?->courier,
            'courierName' => $courier?->name,
            'courierOrderId' => $shipment?->courier_order_id,
            'trackingUrl' => $shipment?->tracking_url,
            'codAmount' => $shipment?->cod_amount !== null ? (float) $shipment->cod_amount : null,
            'declaredWeightGrams' => $shipment?->declared_weight_grams,
            'createdWithCourierAt' => $shipment?->created_with_courier_at?->toIso8601String(),
            'shippedAt' => $shipment?->shipped_at?->toIso8601String(),
            'cancelledWithCourierAt' => $shipment?->cancelled_with_courier_at?->toIso8601String(),
            'lastError' => $shipment?->courier_error,
            'lastErrorAt' => $shipment?->courier_error_at?->toIso8601String(),
            'lastErrorCourier' => $shipment?->last_error_courier,
            // The failed creation got no definite answer: the parcel may exist, so retry needs a person's confirmation.
            'outcomeUnknown' => $unknown,
            // A retry may duplicate a parcel only when there was no definite answer AND the failed courier cannot be
            // searched by our order number (§4.11).
            'retryMayDuplicate' => $unknown && ! ($failed?->supports_reference_lookup ?? false),
            'creatingSince' => $status === ShipmentStatus::CREATING ? $shipment?->creating_started_at?->toIso8601String() : null,
            'syncProblem' => $shipment?->sync_problem,
            'syncProblemAt' => $shipment?->sync_problem_at?->toIso8601String(),
            'statusChangedAt' => $shipment?->status_changed_at?->toIso8601String(),
            'allowedActions' => $this->allowedActions($order, $status, $actor),
        ];
    }

    /**
     * The one place readiness and permissions become the buttons the panel shows. Advisory: every route still enforces
     * its own guards.
     *
     * @return list<string>
     */
    public function allowedActions(Order $order, ShipmentStatus $status, User $actor): array
    {
        if (ShipmentService::readiness($order) !== 'OK') {
            return [];
        }
        $can = fn (PermissionKey $key) => $this->permissions->allows($actor, $key);
        $actions = [];

        if ($status === ShipmentStatus::NOT_CREATED && $can(PermissionKey::SHIPMENT_CREATE) && $can(PermissionKey::COURIER_SELECT)) {
            $actions[] = 'CREATE_SHIPMENT';
        }
        if ($status === ShipmentStatus::CREATION_FAILED) {
            $can(PermissionKey::SHIPMENT_RETRY) && $actions[] = 'RETRY_SHIPMENT';
            $can(PermissionKey::SHIPMENT_COURIER_CHANGE) && $can(PermissionKey::COURIER_SELECT) && $actions[] = 'CHANGE_COURIER';
            $can(PermissionKey::SHIPMENT_RETRY) && $actions[] = 'LINK_EXISTING_PARCEL';
        }
        if ($status === ShipmentStatus::CREATED && $can(PermissionKey::SHIPMENT_CREATE)) {
            $actions[] = 'MARK_SHIPPED';
        }

        return $actions;
    }

    private function isStale(Shipment $shipment): bool
    {
        $started = $shipment->creating_started_at;
        $limit = (int) config('frabrilike.courier.creating_timeout_minutes', 10);

        return $started === null || $started->lt(now()->subMinutes($limit));
    }
}
