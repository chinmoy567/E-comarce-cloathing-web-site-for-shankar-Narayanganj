<?php

namespace App\Services\Courier;

use App\Enums\ActorType;
use App\Enums\OrderStatus;
use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Enums\ShipmentStatus;
use App\Exceptions\Conflict;
use App\Exceptions\InvalidTransition;
use App\Exceptions\NotFound;
use App\Exceptions\Upstream;
use App\Exceptions\ValidationFailed;
use App\Models\Courier;
use App\Models\Order;
use App\Models\Shipment;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use App\Services\Courier\Data\CourierShipmentRequest;
use App\Services\Courier\Data\CourierShipmentResult;
use App\Services\Orders\OrderStateMachine;
use App\Services\Orders\TransitionContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Courier selection, creation, retry, change-courier and hand-over (04-courier §4.1 to 4.5, §4.11; 05-admin §5.5, §5.6;
 * 07 §5.21.5).
 *
 * ONE creation path serves create, retry and change-courier, so their guards cannot diverge. The CREATING status is
 * the concurrency lock: a committed row value, held across requests, processes and page reloads. The courier is called
 * OUTSIDE any transaction, so a slow provider never holds a row lock. There is no automatic retry: a timeout may mean
 * the parcel WAS created.
 *
 * A courier failure changes the shipment only. It never rejects a verified payment, cancels a confirmed order, or marks
 * anything Shipped (§3.5, §5.6): the failure transition has no cascade in OrderStateMachine.
 *
 * Every status write goes through OrderStateMachine. CREATING to CREATED and CREATING to CREATION_FAILED are SYSTEM
 * transitions in the table; the staff member who asked is recorded in the audit log.
 */
final class ShipmentService
{
    /** Shipment states that mean a parcel already exists at the courier. */
    private const PARCEL_EXISTS = [
        ShipmentStatus::CREATED, ShipmentStatus::SHIPPED, ShipmentStatus::IN_TRANSIT, ShipmentStatus::OUT_FOR_DELIVERY,
        ShipmentStatus::DELIVERED, ShipmentStatus::DELIVERY_FAILED, ShipmentStatus::RETURNED,
    ];

    private const INTERRUPTED_MESSAGE = 'Shipment creation was interrupted before the courier answered. The parcel may or may not exist. '
        .'Check the courier merchant panel, then link the parcel or confirm there is none before retrying.';

    public function __construct(
        private readonly CourierService $couriers,
        private readonly OrderStateMachine $machine,
        private readonly AuditLogger $audit,
    ) {}

    // ---- guards shared with the view ---------------------------------------------------------------------------------

    /** @return 'OK'|'ORDER_NOT_READY_FOR_SHIPMENT'|'PAYMENT_NOT_VERIFIED' */
    public static function readiness(Order $order): string
    {
        if (! in_array($order->order_status, [OrderStatus::CONFIRMED, OrderStatus::PROCESSING], true)) {
            return 'ORDER_NOT_READY_FOR_SHIPMENT';
        }
        // §4.3: a bKash shipment needs a verified payment. §4.4: COD needs no payment verification.
        if ($order->payment_method === PaymentMethod::BKASH && $order->payment_status !== PaymentStatus::PAID_VERIFIED) {
            return 'PAYMENT_NOT_VERIFIED';
        }

        return 'OK';
    }

    /** Builds the courier tracking link from the registry template (backend side only). */
    public static function trackingUrl(?string $template, string $courierOrderId, ?string $fromAdapter): ?string
    {
        if ($fromAdapter !== null && str_starts_with($fromAdapter, 'https://')) {
            return $fromAdapter;
        }

        return $template === null || $template === '' ? null : str_replace('{trackingId}', rawurlencode($courierOrderId), $template);
    }

    // ---- the three ways into one creation path -----------------------------------------------------------------------

    public function create(string $orderNumber, string $courierCode, User $actor): Shipment
    {
        return $this->run($orderNumber, $courierCode, 'create', $actor, false);
    }

    public function retry(string $orderNumber, User $actor, bool $confirmNoExistingParcel = false): Shipment
    {
        return $this->run($orderNumber, null, 'retry', $actor, $confirmNoExistingParcel);
    }

    public function changeCourier(string $orderNumber, string $courierCode, User $actor, bool $confirmNoExistingParcel = false): Shipment
    {
        return $this->run($orderNumber, $courierCode, 'change', $actor, $confirmNoExistingParcel);
    }

    /**
     * Phase 1 (transaction): guards and the CREATING lock. Phase 2 (no transaction): the courier call. Phase 3
     * (transaction): the outcome. Phase 3 re-reads the row under lock and matches creating_started_at to this attempt,
     * because the recovery sweep or a later attempt may have moved the row on meanwhile.
     */
    private function run(string $orderNumber, ?string $courierCodeInput, string $mode, User $actor, bool $confirmNoExistingParcel): Shipment
    {
        // ---- Phase 1: guard and take the lock ----
        $prepared = DB::transaction(function () use ($orderNumber, $courierCodeInput, $mode, $actor, $confirmNoExistingParcel) {
            $order = $this->lockOrder($orderNumber);
            $shipment = $this->lockShipment($order);
            $status = $shipment->shipment_status;

            // §4.11 concurrent-creation guard: the committed CREATING row IS the lock.
            if ($status === ShipmentStatus::CREATING) {
                throw Conflict::withCode('SHIPMENT_CREATION_IN_PROGRESS', 'A shipment is already being created for this order.');
            }
            if (in_array($status, self::PARCEL_EXISTS, true)) {
                if ($mode === 'create') {
                    throw Conflict::withCode('SHIPMENT_ALREADY_EXISTS', 'A shipment already exists for this order.');
                }
                throw new InvalidTransition('Retry and change courier are only allowed after a failed shipment creation.');
            }
            if ($mode !== 'create' && $status !== ShipmentStatus::CREATION_FAILED) {
                throw new InvalidTransition('Retry and change courier are only allowed after a failed shipment creation.');
            }

            match (self::readiness($order)) {
                'ORDER_NOT_READY_FOR_SHIPMENT' => throw Conflict::withCode('ORDER_NOT_READY_FOR_SHIPMENT', 'The order must be Confirmed or Processing before a shipment can be created.'),
                'PAYMENT_NOT_VERIFIED' => throw Conflict::withCode('PAYMENT_NOT_VERIFIED', 'The bKash payment must be verified before a shipment can be created.'),
                default => null,
            };

            $courierCode = $mode === 'retry' ? $shipment->courier : $courierCodeInput;
            $courier = $courierCode !== null ? Courier::query()->find($courierCode) : null;
            if ($courier === null || ! $courier->is_enabled || $this->couriers->adapterFor($courier) === null) {
                throw ValidationFailed::withCode('COURIER_UNAVAILABLE', 'That courier is not available.');
            }

            // §4.11 no automatic duplicate: when the last attempt got no definite answer, the parcel may already exist
            // at the courier that failed. Unless that courier can be searched by our order number, a person must check
            // its panel first and say so explicitly.
            if ($status === ShipmentStatus::CREATION_FAILED && $shipment->creation_outcome_unknown && ! $confirmNoExistingParcel) {
                $failedCode = $shipment->last_error_courier ?? $shipment->courier;
                $failed = $failedCode !== null ? Courier::query()->find($failedCode) : null;
                // The lookup runs against the courier chosen NOW, so it only covers the failed attempt when that is the
                // same courier. Switching couriers after an unknown outcome always needs a person.
                if ($failed === null || ! $failed->supports_reference_lookup || $failed->code !== $courier->code) {
                    throw Conflict::withCode('PARCEL_MAY_EXIST', 'The last attempt got no answer from the courier, so a parcel may already exist. '
                        .'Check the courier merchant panel: link the parcel if it is there, or confirm there is none before retrying.');
                }
            }

            $built = $this->buildRequest($order);

            $this->machine->transitionShipmentStatus($order->id, ShipmentStatus::CREATING, TransitionContext::user($actor, "courier {$courier->code}", ['courier' => $courier->code]));
            DB::table('shipments')->where('id', $shipment->id)->update([
                'courier' => $courier->code,
                'cod_amount' => $built['cod'],
                'declared_weight_grams' => $built['weight'],
                'courier_error' => null,
                'courier_error_at' => null,
                'creation_outcome_unknown' => false,
            ]);

            return [
                'order_id' => $order->id,
                'shipment_id' => $shipment->id,
                'previous' => $status,
                'courier' => $courier,
                'request' => $built['request'],
                'attempt' => $this->attemptMarker($shipment->id),
            ];
        });

        /** @var Courier $courier */
        $courier = $prepared['courier'];

        // ---- Phase 2: the courier call, outside any transaction ----
        try {
            $result = null;
            // After a failure the parcel may already exist (the failure could have been a timeout): look it up by our
            // order reference BEFORE creating a second one (§4.11), where the courier supports that.
            if ($prepared['previous'] === ShipmentStatus::CREATION_FAILED) {
                $result = $this->couriers->findShipmentByReference($courier, $prepared['shipment_id'], $prepared['request']->orderReference);
            }
            $result ??= $this->couriers->createShipment($courier, $prepared['shipment_id'], $prepared['request']);
        } catch (CourierCallException $e) {
            $this->recordFailure($prepared, $courier, $e->getMessage(), $e->outcomeIsUnknown(), $actor);
            throw Upstream::withCode('COURIER_REQUEST_FAILED', $e->getMessage());
        } catch (Throwable) {
            $message = 'The courier could not complete the request.';
            $this->recordFailure($prepared, $courier, $message, true, $actor);
            throw Upstream::withCode('COURIER_REQUEST_FAILED', $message);
        }

        // ---- Phase 3: record the parcel ----
        $this->recordSuccess($prepared, $courier, $result, $actor);

        return Shipment::query()->where('order_id', $prepared['order_id'])->firstOrFail();
    }

    /** Writes the created parcel. Failing here is serious: the parcel EXISTS at the courier, so its id is logged. */
    private function recordSuccess(array $prepared, Courier $courier, CourierShipmentResult $result, User $actor): void
    {
        try {
            DB::transaction(function () use ($prepared, $courier, $result, $actor) {
                $order = Order::query()->whereKey($prepared['order_id'])->lockForUpdate()->firstOrFail();
                $current = Shipment::query()->whereKey($prepared['shipment_id'])->lockForUpdate()->firstOrFail();
                $ours = $current->shipment_status === ShipmentStatus::CREATING && $this->attemptMarker($current->id) === $prepared['attempt'];

                if ($current->shipment_status === ShipmentStatus::CREATION_FAILED) {
                    // Recovered as interrupted while this call was still running. The parcel is real, so record it
                    // rather than leave the order looking parcel-less (and invite a duplicate).
                    $this->machine->transitionShipmentStatus($order->id, ShipmentStatus::CREATING, TransitionContext::user($actor, "late courier response ({$courier->code})", ['courier' => $courier->code]));
                } elseif (! $ours) {
                    throw Conflict::withCode('DUPLICATE_PARCEL_CREATED', "The courier created parcel {$result->courierOrderId}, but this order already has another shipment in progress or created. "
                        .'Check the courier merchant panel and cancel the extra parcel there.');
                }

                $this->completeCreation($order, $courier, $result->courierOrderId, $result->trackingUrl, "courier {$courier->code}");
                $this->logAction('shipment_created', $order, $actor, ['courier' => $courier->code, 'courier_order_id' => $result->courierOrderId]);
            });
        } catch (Throwable $e) {
            Log::error('courier parcel created but not recorded: reconcile manually', [
                'order_id' => $prepared['order_id'], 'courier' => $courier->code, 'courier_order_id' => $result->courierOrderId, 'error' => $e->getMessage(),
            ]);
            throw $e;
        }
    }

    /** A failure changes the shipment only (§3.5, §4.11, §5.6): no payment or order status is touched. */
    private function recordFailure(array $prepared, Courier $courier, string $message, bool $outcomeUnknown, User $actor): void
    {
        DB::transaction(function () use ($prepared, $courier, $message, $outcomeUnknown, $actor) {
            $order = Order::query()->whereKey($prepared['order_id'])->lockForUpdate()->firstOrFail();
            $current = Shipment::query()->whereKey($prepared['shipment_id'])->lockForUpdate()->firstOrFail();

            if ($current->shipment_status === ShipmentStatus::CREATING && $this->attemptMarker($current->id) === $prepared['attempt']) {
                $this->machine->transitionShipmentStatus($order->id, ShipmentStatus::CREATION_FAILED, TransitionContext::system(
                    "courier {$courier->code}", ['error' => $message, 'courier' => $courier->code],
                ));
            } elseif ($current->shipment_status === ShipmentStatus::CREATION_FAILED && $this->attemptMarker($current->id) === $prepared['attempt']) {
                // Already recovered as interrupted: replace the guess with the courier's actual answer.
                DB::table('shipments')->where('id', $current->id)->update(['courier_error' => $message, 'courier_error_at' => now()->format('Y-m-d H:i:s.u'), 'last_error_courier' => $courier->code]);
            } else {
                return; // a later attempt owns the row now
            }

            DB::table('shipments')->where('id', $current->id)->update(['creation_outcome_unknown' => $outcomeUnknown]);
            $this->logAction('shipment_creation_failed', $order, $actor, ['courier' => $courier->code, 'outcome_unknown' => $outcomeUnknown]);
        });
        Log::warning('shipment creation failed', ['order_id' => $prepared['order_id'], 'courier' => $courier->code, 'outcome_unknown' => $outcomeUnknown]);
    }

    /** CREATING to CREATED with the parcel's identifiers, then CONFIRMED to PROCESSING (§5.21.4). Inside the caller's transaction. */
    private function completeCreation(Order $order, Courier $courier, string $courierOrderId, ?string $adapterUrl, string $reason): void
    {
        DB::table('shipments')->where('order_id', $order->id)->update([
            'courier' => $courier->code,
            'courier_order_id' => $courierOrderId,
            'tracking_url' => self::trackingUrl($courier->tracking_url_template, $courierOrderId, $adapterUrl),
            'creation_outcome_unknown' => false,
        ]);
        $this->machine->transitionShipmentStatus($order->id, ShipmentStatus::CREATED, TransitionContext::system($reason, ['courier' => $courier->code]));

        // §5.21.4: the order is PROCESSING while the shipment progresses.
        if ($order->refresh()->order_status === OrderStatus::CONFIRMED) {
            $this->machine->transitionOrderStatus($order->id, OrderStatus::PROCESSING, TransitionContext::system('Shipment created'));
        }
    }

    // ---- hand-over ---------------------------------------------------------------------------------------------------

    /** CREATED to SHIPPED: parcel hand-over (§5.21.9). Unreachable from CREATION_FAILED (§4.11, §5.6): there is no such transition. */
    public function markShipped(string $orderNumber, User $actor): Shipment
    {
        return DB::transaction(function () use ($orderNumber, $actor) {
            $order = $this->lockOrder($orderNumber);
            $this->lockShipment($order);
            $this->machine->transitionShipmentStatus($order->id, ShipmentStatus::SHIPPED, TransitionContext::user($actor));
            $this->logAction('shipment_marked_shipped', $order, $actor, []);

            return Shipment::query()->where('order_id', $order->id)->firstOrFail();
        });
    }

    // ---- link a parcel that already exists at the courier ------------------------------------------------------------

    /**
     * The safe way out of an "outcome unknown" failure when the parcel is found in the courier's merchant panel (§4.11:
     * never create a second one). The id is verified with the courier first; where the courier reports the merchant
     * reference it must equal this order's number. Uses only existing transitions: CREATION_FAILED, CREATING, CREATED.
     */
    public function linkExistingParcel(string $orderNumber, string $courierOrderIdInput, User $actor): Shipment
    {
        $courierOrderId = trim($courierOrderIdInput);
        if (! preg_match('/^[A-Za-z0-9][A-Za-z0-9-]{3,63}$/', $courierOrderId)) {
            throw ValidationFailed::withCode('INVALID_COURIER_ORDER_ID', 'Enter the consignment ID exactly as the courier shows it.', [['field' => 'courierOrderId', 'message' => 'Enter the consignment ID exactly as the courier shows it.']]);
        }

        $prepared = DB::transaction(function () use ($orderNumber, $courierOrderId, $actor) {
            $order = $this->lockOrder($orderNumber);
            $shipment = $this->lockShipment($order);
            if ($shipment->shipment_status !== ShipmentStatus::CREATION_FAILED) {
                throw new InvalidTransition('A parcel can only be linked after a failed shipment creation.');
            }
            if (self::readiness($order) !== 'OK') {
                throw Conflict::withCode(self::readiness($order), 'The order is not ready for shipment.');
            }
            $code = $shipment->last_error_courier ?? $shipment->courier;
            $courier = $code !== null ? Courier::query()->find($code) : null;
            if ($courier === null || $this->couriers->adapterFor($courier) === null) {
                throw ValidationFailed::withCode('COURIER_UNAVAILABLE', 'That courier is not available.');
            }
            if (Shipment::query()->where('courier', $courier->code)->where('courier_order_id', $courierOrderId)->exists()) {
                throw Conflict::withCode('PARCEL_ALREADY_LINKED', 'That consignment ID is already linked to another order.');
            }

            $this->machine->transitionShipmentStatus($order->id, ShipmentStatus::CREATING, TransitionContext::user($actor, "link existing parcel ({$courier->code})", ['courier' => $courier->code]));
            DB::table('shipments')->where('id', $shipment->id)->update(['courier' => $courier->code]);

            return [
                'order_id' => $order->id, 'shipment_id' => $shipment->id, 'courier' => $courier, 'order_number' => $order->order_number,
                'previous_error' => $shipment->courier_error ?? self::INTERRUPTED_MESSAGE, 'previous_unknown' => (bool) $shipment->creation_outcome_unknown,
                'attempt' => $this->attemptMarker($shipment->id),
            ];
        });

        /** @var Courier $courier */
        $courier = $prepared['courier'];

        // Verify with the courier, outside any transaction.
        $failure = null;
        try {
            $details = $this->couriers->getShipmentDetails($courier, $prepared['shipment_id'], $courierOrderId);
            if ($details->merchantReference !== null && $details->merchantReference !== $prepared['order_number']) {
                $failure = ['code' => 'PARCEL_ORDER_MISMATCH', 'message' => "Consignment {$courierOrderId} belongs to order {$details->merchantReference} at {$courier->name}, not {$prepared['order_number']}."];
            }
        } catch (CourierCallException $e) {
            // The courier answered with the parcel but an unmapped status: the parcel exists, so linking is right.
            if (! $e->unrecognizedStatus) {
                $failure = ['code' => 'PARCEL_NOT_VERIFIED', 'message' => "{$courier->name} could not confirm consignment {$courierOrderId}: {$e->getMessage()}"];
            }
        }

        DB::transaction(function () use ($prepared, $courier, $courierOrderId, $actor, $failure) {
            $order = Order::query()->whereKey($prepared['order_id'])->lockForUpdate()->firstOrFail();
            $current = Shipment::query()->whereKey($prepared['shipment_id'])->lockForUpdate()->firstOrFail();
            if ($current->shipment_status !== ShipmentStatus::CREATING || $this->attemptMarker($current->id) !== $prepared['attempt']) {
                throw Conflict::withCode('SHIPMENT_CHANGED', 'The shipment changed while the parcel was being verified. Reload and try again.');
            }
            if ($failure !== null) {
                // Back to exactly where it was: still failed, still "outcome unknown" if it was.
                $this->machine->transitionShipmentStatus($order->id, ShipmentStatus::CREATION_FAILED, TransitionContext::system(
                    "link rejected: {$failure['code']}", ['error' => $prepared['previous_error'], 'courier' => $courier->code],
                ));
                DB::table('shipments')->where('id', $current->id)->update(['creation_outcome_unknown' => $prepared['previous_unknown']]);

                return;
            }
            $this->completeCreation($order, $courier, $courierOrderId, null, "linked existing parcel {$courierOrderId} ({$courier->code})");
            $this->logAction('shipment_parcel_linked', $order, $actor, ['courier' => $courier->code, 'courier_order_id' => $courierOrderId]);
        });

        if ($failure !== null) {
            throw ValidationFailed::withCode($failure['code'], $failure['message']);
        }

        return Shipment::query()->where('order_id', $prepared['order_id'])->firstOrFail();
    }

    // ---- recovery of interrupted creations ---------------------------------------------------------------------------

    /**
     * A row still CREATING past the timeout means the process died or restarted mid-call. It moves to CREATION_FAILED
     * with the outcome marked UNKNOWN, so the panel unlocks but a retry still demands a check for an existing parcel.
     * CREATING to CREATION_FAILED is the existing system transition (07 §5.21.9). Returns the number recovered.
     */
    public function recoverStuckCreations(int $limit = 50, ?int $olderThanMinutes = null): int
    {
        $minutes = $olderThanMinutes ?? (int) config('frabrilike.courier.creating_timeout_minutes', 10);
        $cutoff = now()->subMinutes($minutes)->format('Y-m-d H:i:s.u');

        $stuck = Shipment::query()
            ->where('shipment_status', ShipmentStatus::CREATING->value)
            ->where(fn ($q) => $q->whereNull('creating_started_at')->orWhere('creating_started_at', '<', $cutoff))
            ->orderBy('creating_started_at')
            ->limit($limit)
            ->get();

        $recovered = 0;
        foreach ($stuck as $row) {
            try {
                DB::transaction(function () use ($row, &$recovered) {
                    $order = Order::query()->whereKey($row->order_id)->lockForUpdate()->firstOrFail();
                    $current = Shipment::query()->whereKey($row->id)->lockForUpdate()->firstOrFail();
                    if ($current->shipment_status !== ShipmentStatus::CREATING) {
                        return; // finished while we were looking
                    }
                    $this->machine->transitionShipmentStatus($order->id, ShipmentStatus::CREATION_FAILED, TransitionContext::system(
                        'shipment creation interrupted', ['error' => self::INTERRUPTED_MESSAGE, 'courier' => $current->courier],
                    ));
                    DB::table('shipments')->where('id', $current->id)->update(['creation_outcome_unknown' => true]);
                    $recovered++;
                });
            } catch (Throwable $e) {
                Log::error('could not recover a stuck shipment creation', ['shipment_id' => $row->id, 'error' => $e->getMessage()]);
            }
        }
        if ($recovered > 0) {
            Log::warning('recovered interrupted shipment creations', ['recovered' => $recovered]);
        }

        return $recovered;
    }

    // ---- helpers -----------------------------------------------------------------------------------------------------

    public function findOrder(string $orderNumber): Order
    {
        return Order::query()->where('order_number', strtoupper(trim($orderNumber)))->first() ?? throw new NotFound('Order not found.');
    }

    private function lockOrder(string $orderNumber): Order
    {
        return Order::query()->where('order_number', strtoupper(trim($orderNumber)))->lockForUpdate()->first()
            ?? throw new NotFound('Order not found.');
    }

    /** The order's one shipment row, locked. Orders get theirs at creation; this covers a row that is missing. */
    private function lockShipment(Order $order): Shipment
    {
        $shipment = Shipment::query()->where('order_id', $order->id)->lockForUpdate()->first();
        if ($shipment === null) {
            Shipment::query()->forceCreate(['order_id' => $order->id, 'shipment_status' => ShipmentStatus::NOT_CREATED]);
            $shipment = Shipment::query()->where('order_id', $order->id)->lockForUpdate()->firstOrFail();
        }

        return $shipment;
    }

    /** Identifies one CREATING attempt: the exact microsecond the lock was taken. */
    private function attemptMarker(string $shipmentId): ?string
    {
        $value = DB::table('shipments')->where('id', $shipmentId)->value('creating_started_at');

        return $value === null ? null : (string) $value;
    }

    /**
     * The provider-neutral request, from the order row. The amounts are the DISCOUNTED total (§4.2, §8.16b); no new
     * field is introduced (§8.21).
     *
     * @return array{request: CourierShipmentRequest, cod: string, weight: int}
     */
    private function buildRequest(Order $order): array
    {
        foreach (['full_name', 'phone_number', 'division', 'district', 'area_unit_name', 'ward_unit_name', 'detailed_address'] as $field) {
            if (trim((string) $order->{$field}) === '') {
                throw Conflict::withCode('ORDER_NOT_READY_FOR_SHIPMENT', 'The order has no complete delivery address.');
            }
        }

        $rows = DB::table('order_items as oi')
            ->leftJoin('products as p', 'p.id', '=', 'oi.product_id')
            ->where('oi.order_id', $order->id)
            ->orderBy('oi.created_at')
            ->get(['oi.product_name', 'oi.quantity', 'p.weight_grams']);

        $summed = 0;
        $allKnown = $rows->isNotEmpty();
        foreach ($rows as $r) {
            if ($r->weight_grams !== null && (int) $r->weight_grams > 0) {
                $summed += (int) $r->weight_grams * (int) $r->quantity;
            } else {
                $allKnown = false;
            }
        }
        $default = (int) config('frabrilike.courier.default_parcel_weight_grams', 500);
        $weight = $summed > 0 && $allKnown ? $summed : max($summed, $default);

        // Prepaid bKash: the courier collects nothing, or the customer would pay twice (§4.4).
        $cod = $order->payment_method === PaymentMethod::COD ? (string) $order->total_amount : '0.00';

        return [
            'cod' => $cod,
            'weight' => $weight,
            'request' => new CourierShipmentRequest(
                orderReference: $order->order_number,
                recipient: [
                    'name' => $order->full_name,
                    'phone' => $order->phone_number,
                    'division' => $order->division,
                    'district' => $order->district,
                    'area_unit_type' => $order->area_unit_type?->value,
                    'area_unit_name' => $order->area_unit_name,
                    'ward_unit_type' => $order->ward_unit_type?->value,
                    'ward_unit_name' => $order->ward_unit_name,
                    'detailed_address' => $order->detailed_address,
                    'postal_code' => $order->postal_code,
                ],
                items: $rows->map(fn ($r) => ['name' => (string) $r->product_name, 'quantity' => (int) $r->quantity])->all(),
                orderAmount: (string) $order->total_amount,
                codAmount: $cod,
                weightGrams: $weight,
                deliveryInstructions: $order->delivery_instructions,
            ),
        ];
    }

    /** @param array<string, mixed> $new */
    private function logAction(string $action, Order $order, User $actor, array $new): void
    {
        $this->audit->append([
            'entity_type' => 'order',
            'entity_id' => $order->id,
            'action' => $action,
            'new_value' => $new === [] ? null : $new,
            'actor_user_id' => $actor->id,
            'actor_type' => ActorType::USER,
        ]);
    }
}
