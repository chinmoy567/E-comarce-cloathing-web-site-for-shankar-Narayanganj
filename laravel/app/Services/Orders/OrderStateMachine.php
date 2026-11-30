<?php

namespace App\Services\Orders;

use App\Contracts\CourierCancellationPort;
use App\Enums\ActorType;
use App\Enums\OrderStatus;
use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Enums\ShipmentStatus;
use App\Enums\StatusField;
use App\Events\OrderConfirmed;
use App\Exceptions\Conflict;
use App\Exceptions\Forbidden;
use App\Exceptions\InvalidTransition;
use App\Exceptions\NotFound;
use App\Exceptions\NotImplemented;
use App\Exceptions\ValidationFailed;
use App\Models\Order;
use App\Models\OrderStatusHistory;
use App\Models\Shipment;
use App\Services\Audit\AuditLogger;
use App\Services\Auth\PermissionService;
use App\Services\Catalogue\InventoryService;
use BackedEnum;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The one writer of orders.order_status, orders.payment_status and shipments.shipment_status (spec 12,
 * 07-order-state-machine 5.21). Each public method changes exactly ONE status column, under a row lock, after
 * checking the transition table, the precondition, the actor and the reason, then runs the side effects and writes
 * the history and audit rows in the same transaction.
 *
 * The database trigger from migration 001350 refuses any other writer: this class sets @frabrilike_transition_ctx
 * = 1 for the duration of its writes and clears it in a finally block, because a MySQL user variable lives for
 * the whole connection and not for the transaction.
 */
final class OrderStateMachine
{
    /** How deep nested state-machine calls are on this connection; the marker is cleared at depth 0. */
    private static int $depth = 0;

    public function __construct(
        private readonly InventoryService $inventory,
        private readonly PermissionService $permissions,
        private readonly AuditLogger $audit,
    ) {}

    /** True while a transition is writing (used by the model-level fallback guard). */
    public static function isWriting(): bool
    {
        return self::$depth > 0;
    }

    public function transitionOrderStatus(string $orderId, OrderStatus $to, TransitionContext $ctx): Order
    {
        return $this->guarded(function () use ($orderId, $to, $ctx) {
            $order = $this->lock($orderId);
            $from = $order->order_status;
            $rule = $this->authorise('order', $order, $from, $to, $ctx);

            $this->orderPrecondition($rule['pre'], $order);
            $this->requireReason($rule, $ctx);

            if ($to === OrderStatus::CANCELLED && in_array($from, [OrderStatus::CONFIRMED, OrderStatus::PROCESSING], true)) {
                $this->cancelAtCourier($order);
            }

            if ($to === OrderStatus::CONFIRMED) {
                $this->decrementStock($order, $ctx);
            }

            $columns = ['order_status' => $to->value];
            if ($to === OrderStatus::CANCELLED) {
                $columns += [
                    'cancellation_reason' => $ctx->reason,
                    'cancelled_at' => $this->now(),
                    'cancelled_by' => $ctx->actor?->id,
                ];
            }
            $this->writeOrder($order, 'order_status', $from->value, $columns);

            // 5.1: one uniform restoration rule, whatever the path into CANCELLED or RETURNED.
            if (in_array($to, [OrderStatus::CANCELLED, OrderStatus::RETURNED], true) && $this->everConfirmed($order)) {
                $this->inventory->restoreStock($this->stockLines($order), $order->id, "order {$order->order_number} {$to->value}", $ctx->actor?->id);
            }

            $this->record($order, StatusField::ORDER_STATUS, $from->value, $to->value, $ctx);

            if ($to === OrderStatus::CONFIRMED) {
                $event = new OrderConfirmed($order->id, $order->order_number, (string) $order->total_amount);
                // 6.3 / 6.8: after commit, once, and a failing listener never touches the order.
                DB::afterCommit(function () use ($event) {
                    try {
                        Event::dispatch($event);
                    } catch (Throwable $e) {
                        Log::error('order.confirmed listener failed', ['order_id' => $event->orderId, 'error' => $e::class]);
                    }
                });
            }

            return $order->refresh();
        });
    }

    public function transitionPaymentStatus(string $orderId, PaymentStatus $to, TransitionContext $ctx): Order
    {
        return $this->guarded(function () use ($orderId, $to, $ctx) {
            $order = $this->lock($orderId);
            $from = $order->payment_status;
            $rule = $this->authorise('payment', $order, $from, $to, $ctx);

            $this->orderPrecondition($rule['pre'], $order);
            $this->requireReason($rule, $ctx);

            $columns = ['payment_status' => $to->value];
            if ($to === PaymentStatus::REJECTED) {
                $columns['last_payment_rejected_at'] = $this->now();
            }
            $this->writeOrder($order, 'payment_status', $from->value, $columns);

            $this->record($order, StatusField::PAYMENT_STATUS, $from->value, $to->value, $ctx);

            return $order->refresh();
        });
    }

    public function transitionShipmentStatus(string $orderId, ShipmentStatus $to, TransitionContext $ctx): Order
    {
        return $this->guarded(function () use ($orderId, $to, $ctx) {
            $order = $this->lock($orderId);
            $shipment = Shipment::query()->where('order_id', $order->id)->lockForUpdate()->first()
                ?? throw new NotFound('Shipment not found.');
            $from = $shipment->shipment_status;
            $rule = $this->authorise('shipment', $order, $from, $to, $ctx);

            $this->requireReason($rule, $ctx);

            $columns = ['shipment_status' => $to->value, 'status_changed_at' => $this->now()];
            switch ($to) {
                case ShipmentStatus::CREATION_FAILED:
                    // 5.21.5: keep the error for the admin panel; nothing else changes.
                    $columns += [
                        'courier_error' => isset($ctx->relatedEvent['error']) ? (string) $ctx->relatedEvent['error'] : $ctx->reason,
                        'courier_error_at' => $this->now(),
                        'last_error_courier' => $ctx->relatedEvent['courier'] ?? $shipment->courier,
                    ];
                    break;
                case ShipmentStatus::CREATING:
                    $columns['creating_started_at'] = $this->now();
                    break;
                case ShipmentStatus::CREATED:
                    $columns += ['created_with_courier_at' => $this->now(), 'courier_error' => null, 'courier_error_at' => null];
                    break;
                case ShipmentStatus::SHIPPED:
                    $columns['shipped_at'] = $this->now();
                    break;
                case ShipmentStatus::RETURNED:
                    $columns['return_reason'] = $ctx->reason;
                    break;
                default:
                    break;
            }

            $updated = DB::table('shipments')->where('id', $shipment->id)->where('shipment_status', $from->value)
                ->update($columns + ['updated_at' => $this->now()]);
            if ($updated !== 1) {
                throw new InvalidTransition('Shipment status changed while this update was being applied.');
            }

            $this->record($order, StatusField::SHIPMENT_STATUS, $from->value, $to->value, $ctx);

            // 5.21.4 / 5.21.6: DELIVERED and RETURNED cascade into the order in this same transaction.
            // A failure here rolls back the shipment write too. Failure states never cascade (5.21.5).
            $order->refresh();
            if ($order->order_status === OrderStatus::PROCESSING) {
                if ($to === ShipmentStatus::DELIVERED) {
                    $this->transitionOrderStatus($order->id, OrderStatus::DELIVERED, TransitionContext::system('Courier reported delivery', ['cascade' => 'shipment.DELIVERED']));
                } elseif ($to === ShipmentStatus::RETURNED) {
                    $this->transitionOrderStatus($order->id, OrderStatus::RETURNED, TransitionContext::system('Courier returned the parcel', ['cascade' => 'shipment.RETURNED']));
                }
            }

            return $order->refresh();
        });
    }

    /** 5.21.3: a computed condition, never stored. */
    public function hasCodCollectionDiscrepancy(Order $order): bool
    {
        return $order->payment_method === PaymentMethod::COD
            && $order->order_status === OrderStatus::DELIVERED
            && $order->payment_status === PaymentStatus::PENDING_COLLECTION;
    }

    // ---- engine ---------------------------------------------------------------------------------------------

    /** One transaction; the trigger marker is set for the writes and always cleared by the outermost call. */
    private function guarded(Closure $work): Order
    {
        return DB::transaction(function () use ($work) {
            self::$depth++;
            DB::statement('SET @frabrilike_transition_ctx = 1');

            try {
                return $work();
            } finally {
                if (--self::$depth === 0) {
                    DB::statement('SET @frabrilike_transition_ctx = NULL');
                }
            }
        });
    }

    private function lock(string $orderId): Order
    {
        return Order::query()->whereKey($orderId)->lockForUpdate()->first() ?? throw new NotFound('Order not found.');
    }

    /**
     * Steps 2 to 4: the pair must be in the table for this payment method (409), then the actor must be allowed
     * and hold the permission (403). The precondition and the reason are checked by the callers right after.
     */
    private function authorise(string $kind, Order $order, BackedEnum $from, BackedEnum $to, TransitionContext $ctx): array
    {
        $rule = Transitions::find($kind, $from, $to, $order->payment_method);
        if ($rule === null) {
            throw new InvalidTransition("Changing the {$kind} status from {$from->value} to {$to->value} is not allowed.");
        }

        return $this->checkActor($rule, $ctx);
    }

    private function checkActor(array $rule, TransitionContext $ctx): array
    {
        if (! in_array($ctx->actorType, $rule['actors'], true)) {
            throw Forbidden::withCode('FORBIDDEN', 'This change cannot be made by this kind of actor.');
        }
        if ($ctx->actorType === TransitionContext::USER) {
            $granted = $ctx->actor !== null && $rule['permissions'] !== [] && collect($rule['permissions'])
                ->contains(fn ($key) => $this->permissions->allows($ctx->actor, $key));
            if (! $granted) {
                throw Forbidden::withCode('FORBIDDEN', 'You do not have permission to make this change.');
            }
        }

        return $rule;
    }

    private function orderPrecondition(?string $pre, Order $order): void
    {
        $failed = match ($pre) {
            Transitions::PAYMENT_VERIFIED => $order->payment_status !== PaymentStatus::PAID_VERIFIED
                ? 'The payment must be verified before this order can be confirmed.' : null,
            Transitions::PAYMENT_AWAITING_REVIEW => $order->order_status !== OrderStatus::PENDING_CONFIRMATION
                ? 'The payment of this order can no longer be reviewed.' : null,
            Transitions::SHIPMENT_DELIVERED => $this->shipmentStatus($order) !== ShipmentStatus::DELIVERED
                ? 'The shipment must be delivered first.' : null,
            Transitions::SHIPMENT_RETURNED_OR_MANUAL => null, // a manual return is allowed; the reason rule covers it
            default => null,
        };

        if ($failed !== null) {
            throw Conflict::withCode('TRANSITION_PRECONDITION_FAILED', $failed);
        }
    }

    private function requireReason(array $rule, TransitionContext $ctx): void
    {
        if (in_array($ctx->actorType, $rule['reasonFrom'], true) && $ctx->reason === null) {
            throw ValidationFailed::withCode('REASON_REQUIRED', 'A reason is required for this change.', [['field' => 'reason', 'message' => 'A reason is required.']]);
        }
    }

    private function shipmentStatus(Order $order): ?ShipmentStatus
    {
        return Shipment::query()->where('order_id', $order->id)->first()?->shipment_status;
    }

    // ---- side effects ---------------------------------------------------------------------------------------

    /** 5.1: atomic check-and-decrement at CONFIRMED; a shortage aborts the whole confirmation. */
    private function decrementStock(Order $order, TransitionContext $ctx): void
    {
        $result = $this->inventory->decrementStock($this->stockLines($order), $order->id, $ctx->actor?->id);
        if (! $result->isOk()) {
            throw Conflict::withCode(
                'INSUFFICIENT_STOCK',
                'There is not enough stock to confirm this order.',
                array_map(fn (array $s) => ['field' => $s['variant_id'], 'message' => "Requested {$s['requested']}, available {$s['available']}."], $result->insufficient),
            );
        }
    }

    /** @return list<array{variant_id: string, quantity: int}> */
    private function stockLines(Order $order): array
    {
        return $order->items()->whereNotNull('product_variant_id')->get(['product_variant_id', 'quantity'])
            ->map(fn ($i) => ['variant_id' => $i->product_variant_id, 'quantity' => (int) $i->quantity])->all();
    }

    private function everConfirmed(Order $order): bool
    {
        return OrderStatusHistory::query()
            ->where('order_id', $order->id)
            ->where('status_field', StatusField::ORDER_STATUS->value)
            ->where('new_status', OrderStatus::CONFIRMED->value)
            ->exists();
    }

    /**
     * 5.21.7: a parcel that exists at the courier must be cancelled there first. No port installed = fail closed;
     * a refusal blocks the cancellation. Nothing has been written yet when this throws.
     */
    private function cancelAtCourier(Order $order): void
    {
        $shipment = Shipment::query()->where('order_id', $order->id)->lockForUpdate()->first();
        if ($shipment === null || ! in_array($shipment->shipment_status, [
            // CREATING counts too: a parcel may be coming into existence right now, so the port blocks the cancellation
            // instead of letting it race the courier call (spec 14).
            ShipmentStatus::CREATING, ShipmentStatus::CREATED, ShipmentStatus::SHIPPED, ShipmentStatus::IN_TRANSIT,
            ShipmentStatus::OUT_FOR_DELIVERY, ShipmentStatus::DELIVERY_FAILED,
        ], true)) {
            return;
        }

        if (! app()->bound(CourierCancellationPort::class)) {
            throw NotImplemented::withCode('COURIER_CANCELLATION_UNAVAILABLE', 'This order has a courier shipment and courier cancellation is not available yet.');
        }

        $outcome = app(CourierCancellationPort::class)->cancel($shipment);
        if (! $outcome->cancelled) {
            $why = $outcome->reason !== null ? ' '.$outcome->reason : '';
            throw Conflict::withCode('COURIER_CANCELLATION_FAILED', 'The courier could not cancel the shipment, so the order was not cancelled.'.$why);
        }
    }

    // ---- writes ---------------------------------------------------------------------------------------------

    /** An atomic conditional update: it only lands if the status is still what was validated. */
    private function writeOrder(Order $order, string $column, string $expected, array $columns): void
    {
        $updated = DB::table('orders')->where('id', $order->id)->where($column, $expected)
            ->update($columns + ['updated_at' => $this->now()]);
        if ($updated !== 1) {
            throw new InvalidTransition('The order changed while this update was being applied.');
        }
    }

    /** 5.21.11: one history row and one audit row per applied transition. */
    private function record(Order $order, StatusField $field, string $previous, string $new, TransitionContext $ctx): void
    {
        $actorType = $ctx->actorType === TransitionContext::USER ? ActorType::USER : ActorType::SYSTEM;

        OrderStatusHistory::query()->create([
            'order_id' => $order->id,
            'status_field' => $field,
            'previous_status' => $previous,
            'new_status' => $new,
            'reason' => $ctx->reason,
            'actor_user_id' => $ctx->actor?->id,
            'actor_type' => $actorType,
        ]);

        $this->audit->append([
            'entity_type' => 'order',
            'entity_id' => $order->id,
            'action' => $field->value.'_change',
            'previous_value' => ['status' => $previous],
            'new_value' => array_filter([
                'status' => $new,
                'initiated_by' => $ctx->actorType,
                'related_event' => $ctx->relatedEvent === [] ? null : $ctx->relatedEvent,
            ], fn ($v) => $v !== null),
            'reason' => $ctx->reason,
            'actor_user_id' => $ctx->actor?->id,
            'actor_type' => $actorType,
        ]);
    }

    private function now(): string
    {
        return now()->format('Y-m-d H:i:s.u');
    }
}
