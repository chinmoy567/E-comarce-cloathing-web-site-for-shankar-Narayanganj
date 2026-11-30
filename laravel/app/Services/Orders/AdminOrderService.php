<?php

namespace App\Services\Orders;

use App\Enums\ActorType;
use App\Enums\OrderStatus;
use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Enums\PermissionKey;
use App\Enums\ShipmentStatus;
use App\Enums\StatusField;
use App\Exceptions\Conflict;
use App\Exceptions\InvalidTransition;
use App\Exceptions\NotFound;
use App\Models\AuditLog;
use App\Models\Order;
use App\Models\OrderStatusHistory;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use App\Services\Auth\PermissionService;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * The back-office view of orders (spec 13, 05-admin-operations 5.2 to 5.4). Reads build the list and detail
 * shapes; every status change is handed to OrderStateMachine and nothing here writes a status column. The only
 * direct write is the narrow order-information edit, which cannot reach a status, an amount, the coupon snapshot
 * or a line item.
 */
final class AdminOrderService
{
    /** The 3.4 rejection reasons, offered as a dropdown next to the required free text. */
    public const REJECTION_REASONS = [
        'INVALID_TRANSACTION_ID' => 'Invalid Transaction ID',
        'TRANSACTION_MISMATCH' => 'Transaction details do not match',
        'INCORRECT_AMOUNT' => 'Incorrect amount',
        'UNVERIFIABLE' => 'Payment could not be verified',
        'UNCLEAR_SCREENSHOT' => 'Screenshot is unclear',
        'PAYMENT_NOT_COMPLETED' => 'Payment was not completed',
        'OTHER' => 'Other',
    ];

    /** Order columns an operator may correct before a shipment exists. */
    public const CONTACT_FIELDS = [
        'full_name', 'phone_number', 'division', 'district', 'area_unit_type', 'area_unit_name',
        'ward_unit_type', 'ward_unit_name', 'detailed_address', 'postal_code',
    ];

    private const UNCONFIRMED = [OrderStatus::PENDING_CONFIRMATION, OrderStatus::COD_VERIFICATION_PENDING];

    public function __construct(
        private readonly OrderStateMachine $machine,
        private readonly PermissionService $permissions,
        private readonly AuditLogger $audit,
    ) {}

    // ---- list -----------------------------------------------------------------------------------------------

    /**
     * @param  array<string, mixed>  $f  validated filters, see AdminOrderListRequest
     */
    public function paginate(array $f, int $perPage, int $page): LengthAwarePaginator
    {
        $query = Order::query()
            ->join('customers', 'customers.id', '=', 'orders.customer_id')
            ->leftJoin('shipments', 'shipments.order_id', '=', 'orders.id')
            ->select('orders.*', 'customers.account_type as customer_account_type')
            ->selectRaw("COALESCE(shipments.shipment_status, 'NOT_CREATED') as shipment_state");

        $this->applyFilters($query, $f);

        $sort = match ($f['sort'] ?? 'placed') {
            'amount' => 'orders.total_amount',
            'rejected' => 'orders.last_payment_rejected_at',
            default => 'orders.created_at',
        };
        $direction = ($f['direction'] ?? 'desc') === 'asc' ? 'asc' : 'desc';

        return $query->orderBy($sort, $direction)->orderBy('orders.id')->paginate($perPage, ['*'], 'page', $page);
    }

    /** The tabs of the list screen: label => the filter set each one applies. */
    public static function tabs(): array
    {
        return [
            'all' => 'All',
            'pending_verification' => 'Pending verification',
            'cod_pending' => 'COD pending',
            'confirmed' => 'Confirmed',
            'processing' => 'Processing',
            'delivered' => 'Delivered',
            'cancelled' => 'Cancelled',
            'returned' => 'Returned',
        ];
    }

    private function applyFilters(Builder $query, array $f): void
    {
        match ($f['tab'] ?? 'all') {
            'pending_verification' => $query->where('orders.payment_method', PaymentMethod::BKASH->value)
                ->where('orders.order_status', OrderStatus::PENDING_CONFIRMATION->value)
                ->where('orders.payment_status', PaymentStatus::PENDING_VERIFICATION->value),
            'cod_pending' => $query->where('orders.order_status', OrderStatus::COD_VERIFICATION_PENDING->value),
            'confirmed' => $query->where('orders.order_status', OrderStatus::CONFIRMED->value),
            'processing' => $query->where('orders.order_status', OrderStatus::PROCESSING->value),
            'delivered' => $query->where('orders.order_status', OrderStatus::DELIVERED->value),
            'cancelled' => $query->where('orders.order_status', OrderStatus::CANCELLED->value),
            'returned' => $query->where('orders.order_status', OrderStatus::RETURNED->value),
            default => null,
        };

        if (! empty($f['order_status'])) {
            $query->whereIn('orders.order_status', $f['order_status']);
        }
        if (! empty($f['payment_status'])) {
            $query->whereIn('orders.payment_status', $f['payment_status']);
        }
        if (! empty($f['shipment_status'])) {
            $query->whereIn(DB::raw("COALESCE(shipments.shipment_status, 'NOT_CREATED')"), $f['shipment_status']);
        }
        if (! empty($f['payment_method'])) {
            $query->where('orders.payment_method', $f['payment_method']);
        }
        if (($f['guest'] ?? null) !== null) {
            $query->where('customers.account_type', $f['guest'] ? 'GUEST' : 'REGISTERED');
        }
        if (($f['has_coupon'] ?? null) !== null) {
            $f['has_coupon'] ? $query->whereNotNull('orders.coupon_code') : $query->whereNull('orders.coupon_code');
        }
        if (! empty($f['cod_discrepancy'])) {
            $this->discrepancy($query);
        }
        if (! empty($f['stale'])) {
            $this->stale($query);
        }
        if (! empty($f['attention'])) {
            $query->where(function (Builder $q) {
                $q->where(fn (Builder $s) => $this->stale($s))
                    ->orWhere(fn (Builder $s) => $s->where('orders.payment_status', PaymentStatus::REJECTED->value)
                        ->where('orders.payment_method', PaymentMethod::BKASH->value)
                        ->whereIn('orders.order_status', array_map(fn ($o) => $o->value, self::UNCONFIRMED)))
                    ->orWhere('shipments.shipment_status', ShipmentStatus::CREATION_FAILED->value)
                    ->orWhere(fn (Builder $s) => $this->discrepancy($s));
            });
        }
        if (! empty($f['placed_from'])) {
            $query->where('orders.created_at', '>=', $this->dayStartUtc($f['placed_from']));
        }
        if (! empty($f['placed_to'])) {
            $query->where('orders.created_at', '<', $this->dayStartUtc($f['placed_to'])->addDay());
        }
        if (! empty($f['q'])) {
            $term = '%'.addcslashes((string) $f['q'], '\\%_').'%';
            $query->where(function (Builder $q) use ($term) {
                $q->where('orders.order_number', 'like', $term)
                    ->orWhere('orders.full_name', 'like', $term)
                    ->orWhere('orders.phone_number', 'like', $term);
            });
        }
    }

    /** 5.21.3: computed at query time, never stored. */
    private function discrepancy(Builder $query): void
    {
        $query->where('orders.payment_method', PaymentMethod::COD->value)
            ->where('orders.order_status', OrderStatus::DELIVERED->value)
            ->where('orders.payment_status', PaymentStatus::PENDING_COLLECTION->value);
    }

    /** 3.4: a surfacing filter only. */
    private function stale(Builder $query): void
    {
        $query->whereIn('orders.order_status', array_map(fn ($o) => $o->value, self::UNCONFIRMED))
            ->where('orders.created_at', '<', now()->subHours((int) config('frabrilike.orders.stale_hours', 24)));
    }

    /** A Dhaka calendar day as its UTC start. */
    private function dayStartUtc(string $date): Carbon
    {
        return Carbon::parse($date, config('site.timezone', 'Asia/Dhaka'))->startOfDay()->utc();
    }

    // ---- detail ---------------------------------------------------------------------------------------------

    public function find(string $orderNumber): Order
    {
        return Order::query()
            ->with(['customer', 'items', 'shipment', 'paymentProof'])
            ->where('order_number', strtoupper(trim($orderNumber)))
            ->first() ?? throw new NotFound('Order not found.');
    }

    /** @return array<string, mixed> */
    public function detail(Order $order, User $actor): array
    {
        $canPayment = $actor->can(PermissionKey::PAYMENT_VIEW->value);
        $canReview = $actor->can(PermissionKey::PAYMENT_REVIEW->value);

        return [
            'order' => $order,
            'isGuest' => $order->customer?->account_type->value === 'GUEST',
            'shipmentStatus' => $order->shipment?->shipment_status ?? ShipmentStatus::NOT_CREATED,
            'hasDiscrepancy' => $this->machine->hasCodCollectionDiscrepancy($order),
            'allowedActions' => $this->allowedActions($order, $actor),
            'canViewPayment' => $canPayment,
            'canReviewPayment' => $canReview,
            'history' => $this->history($order),
            'paymentEvents' => $canPayment && $canReview ? $this->paymentEvents($order) : [],
            'rejectionReasons' => self::REJECTION_REASONS,
            'editable' => $this->isEditable($order),
        ];
    }

    /** @return list<OrderStatusHistory> newest first, three statuses together (5.21.11) */
    public function history(Order $order): array
    {
        return OrderStatusHistory::query()->with('actor')
            ->where('order_id', $order->id)
            ->orderByDesc('created_at')->orderByDesc('id')
            ->get()->all();
    }

    /**
     * The payment trail of a bKash order (5.21.2): every submission and every rejection, oldest first. There is no
     * separate submissions table: a submission is the audit row written when the customer sent details, and a
     * rejection is the status-history row with its reason and the rejecting user.
     *
     * @return list<array{at: Carbon, kind: string, transactionId: ?string, hasProof: bool, reason: ?string, by: ?string}>
     */
    public function paymentEvents(Order $order): array
    {
        $events = [];

        AuditLog::query()->where('entity_type', 'order')->where('entity_id', $order->id)->where('action', 'payment_submitted')
            ->orderBy('created_at')->orderBy('id')->get()
            ->each(function (AuditLog $log) use (&$events) {
                $events[] = [
                    'at' => $log->created_at,
                    'kind' => 'submitted',
                    'transactionId' => $log->previous_value['transactionId'] ?? null,
                    'hasProof' => (bool) ($log->new_value['hasProof'] ?? false),
                    'reason' => null,
                    'by' => null,
                ];
            });

        OrderStatusHistory::query()->with('actor')->where('order_id', $order->id)
            ->where('status_field', StatusField::PAYMENT_STATUS->value)
            ->whereIn('new_status', [PaymentStatus::REJECTED->value, PaymentStatus::PAID_VERIFIED->value])
            ->orderBy('created_at')->get()
            ->each(function (OrderStatusHistory $row) use (&$events) {
                $events[] = [
                    'at' => $row->created_at,
                    'kind' => $row->new_status === PaymentStatus::REJECTED->value ? 'rejected' : 'verified',
                    'transactionId' => null,
                    'hasProof' => false,
                    'reason' => $row->reason,
                    'by' => $row->actor?->user_identifier,
                ];
            });

        usort($events, fn ($a, $b) => $a['at'] <=> $b['at']);

        return $events;
    }

    /**
     * The buttons this actor may press right now: the transition table, the actor's permission and the
     * precondition, all evaluated the way the state machine will evaluate them again on the click.
     *
     * @return list<string>
     */
    public function allowedActions(Order $order, User $actor): array
    {
        $can = fn (PermissionKey $key) => $this->permissions->allows($actor, $key);
        $actions = [];
        $bkash = $order->payment_method === PaymentMethod::BKASH;
        $awaiting = $order->order_status === OrderStatus::PENDING_CONFIRMATION;

        if ($bkash && $awaiting && $order->payment_status === PaymentStatus::PENDING_VERIFICATION) {
            $can(PermissionKey::PAYMENT_VERIFY) && $actions[] = 'verify_payment';
            $can(PermissionKey::PAYMENT_REJECT) && $actions[] = 'reject_payment';
        }
        if ($bkash && $awaiting && $order->payment_status === PaymentStatus::PAID_VERIFIED && $can(PermissionKey::ORDER_CONFIRM)) {
            $actions[] = 'confirm';
        }
        if (! $bkash && $order->order_status === OrderStatus::COD_VERIFICATION_PENDING
            && $can(PermissionKey::ORDER_COD_CONFIRM) && $can(PermissionKey::ORDER_CONFIRM)) {
            $actions[] = 'cod_confirm';
        }
        if ($order->order_status === OrderStatus::CONFIRMED && $can(PermissionKey::ORDER_UPDATE)) {
            $actions[] = 'processing';
        }
        if (Transitions::find('order', $order->order_status, OrderStatus::CANCELLED, $order->payment_method) !== null && $can(PermissionKey::ORDER_CANCEL)) {
            $actions[] = 'cancel';
        }
        if ($this->machine->hasCodCollectionDiscrepancy($order) && $can(PermissionKey::ORDER_UPDATE)) {
            $actions[] = 'cod_collected';
            $actions[] = 'cod_not_recoverable';
        }

        return $actions;
    }

    // ---- actions: each one is a call into the state machine ---------------------------------------------------

    public function verifyPayment(string $orderNumber, User $actor): Order
    {
        $order = $this->find($orderNumber);
        $this->requireMethod($order, PaymentMethod::BKASH);

        return $this->machine->transitionPaymentStatus($order->id, PaymentStatus::PAID_VERIFIED, TransitionContext::user($actor));
    }

    public function rejectPayment(string $orderNumber, User $actor, ?string $reason, ?string $reasonCode): Order
    {
        $order = $this->find($orderNumber);
        $this->requireMethod($order, PaymentMethod::BKASH);
        $related = $reasonCode === null ? [] : ['reasonCode' => $reasonCode];

        return $this->machine->transitionPaymentStatus($order->id, PaymentStatus::REJECTED, TransitionContext::user($actor, $reason, $related));
    }

    public function confirm(string $orderNumber, User $actor): Order
    {
        $order = $this->find($orderNumber);
        $this->requireMethod($order, PaymentMethod::BKASH);

        return $this->machine->transitionOrderStatus($order->id, OrderStatus::CONFIRMED, TransitionContext::user($actor));
    }

    public function confirmCod(string $orderNumber, User $actor): Order
    {
        $order = $this->find($orderNumber);
        $this->requireMethod($order, PaymentMethod::COD);

        return $this->machine->transitionOrderStatus($order->id, OrderStatus::CONFIRMED, TransitionContext::user($actor));
    }

    public function startProcessing(string $orderNumber, User $actor): Order
    {
        $order = $this->find($orderNumber);

        return $this->machine->transitionOrderStatus($order->id, OrderStatus::PROCESSING, TransitionContext::user($actor));
    }

    public function cancel(string $orderNumber, User $actor, ?string $reason): Order
    {
        $order = $this->find($orderNumber);

        return $this->machine->transitionOrderStatus($order->id, OrderStatus::CANCELLED, TransitionContext::user($actor, $reason));
    }

    /** 5.21.3: a delivered COD order whose cash is still PENDING_COLLECTION, resolved by hand. */
    public function resolveCollection(string $orderNumber, User $actor, string $outcome, ?string $reason): Order
    {
        $order = $this->find($orderNumber);
        $this->requireMethod($order, PaymentMethod::COD);
        if (! $this->machine->hasCodCollectionDiscrepancy($order)) {
            throw new InvalidTransition('Only a delivered COD order that is still waiting for its cash can be resolved here.');
        }

        $to = $outcome === 'COLLECTED' ? PaymentStatus::PAID_COLLECTED : PaymentStatus::REJECTED;
        $reason = $outcome === 'COLLECTED' ? ($reason ?: 'Cash collected (manual resolution)') : $reason;

        return $this->machine->transitionPaymentStatus($order->id, $to, TransitionContext::user($actor, $reason, ['resolution' => $outcome]));
    }

    private function requireMethod(Order $order, PaymentMethod $expected): void
    {
        if ($order->payment_method !== $expected) {
            throw Conflict::withCode('PAYMENT_METHOD_MISMATCH', $expected === PaymentMethod::BKASH
                ? 'This action is for bKash orders; this order is cash on delivery.'
                : 'This action is for cash on delivery orders; this order is paid by bKash.');
        }
    }

    // ---- narrow edit (5.2 "update order information") ---------------------------------------------------------

    /** Contact, address and delivery instructions are correctable until a courier shipment exists. */
    public function isEditable(Order $order): bool
    {
        $status = $order->shipment?->shipment_status ?? ShipmentStatus::NOT_CREATED;

        return $status === ShipmentStatus::NOT_CREATED;
    }

    /**
     * @param  array<string, mixed>  $changes  only whitelisted keys (the Form Request guarantees it)
     *
     * @throws Conflict ORDER_LOCKED_FOR_EDIT
     */
    public function update(string $orderNumber, User $actor, array $changes): Order
    {
        return DB::transaction(function () use ($orderNumber, $actor, $changes) {
            $found = $this->find($orderNumber);
            $order = Order::query()->whereKey($found->id)->lockForUpdate()->firstOrFail();
            $order->setRelation('shipment', $found->shipment);

            $locked = array_diff_key($changes, ['internal_note' => true]);
            if ($locked !== [] && ! $this->isEditable($found)) {
                throw Conflict::withCode('ORDER_LOCKED_FOR_EDIT', 'Contact, address and delivery instructions cannot be changed once a shipment exists.');
            }

            $before = [];
            $after = [];
            foreach ($changes as $column => $value) {
                $current = $order->getAttribute($column);
                $current = $current instanceof \BackedEnum ? $current->value : $current;
                if ((string) $current === (string) $value) {
                    continue;
                }
                $before[$column] = $current;
                $after[$column] = $value;
            }

            if ($after === []) {
                return $found;
            }

            $order->fill($after)->save();

            $this->audit->append([
                'entity_type' => 'order',
                'entity_id' => $order->id,
                'action' => 'order_updated',
                'previous_value' => $before,
                'new_value' => $after,
                'actor_user_id' => $actor->id,
                'actor_type' => ActorType::USER,
            ]);

            return $this->find($orderNumber);
        });
    }

    // ---- dashboard --------------------------------------------------------------------------------------------

    /** @return array<string, int> */
    public function summary(?Carbon $since = null): array
    {
        $since ??= now()->setTimezone(config('site.timezone', 'Asia/Dhaka'))->startOfDay()->utc();
        $unconfirmed = array_map(fn ($o) => $o->value, self::UNCONFIRMED);

        $stale = Order::query()->whereIn('order_status', $unconfirmed)
            ->where('created_at', '<', now()->subHours((int) config('frabrilike.orders.stale_hours', 24)))->count();

        return [
            'newOrders' => Order::query()->where('created_at', '>', $since)->count(),
            'awaitingBkashVerification' => Order::query()->where('payment_method', PaymentMethod::BKASH->value)
                ->where('order_status', OrderStatus::PENDING_CONFIRMATION->value)
                ->where('payment_status', PaymentStatus::PENDING_VERIFICATION->value)->count(),
            'codAwaitingConfirmation' => Order::query()->where('order_status', OrderStatus::COD_VERIFICATION_PENDING->value)->count(),
            'rejectedAwaitingResubmission' => Order::query()->where('payment_method', PaymentMethod::BKASH->value)
                ->where('order_status', OrderStatus::PENDING_CONFIRMATION->value)
                ->where('payment_status', PaymentStatus::REJECTED->value)->count(),
            'staleUnconfirmed' => $stale,
            'shipmentCreationFailed' => DB::table('shipments')->where('shipment_status', ShipmentStatus::CREATION_FAILED->value)->count(),
            'codCollectionDiscrepancies' => Order::query()->where('payment_method', PaymentMethod::COD->value)
                ->where('order_status', OrderStatus::DELIVERED->value)
                ->where('payment_status', PaymentStatus::PENDING_COLLECTION->value)->count(),
            'totalOrders' => Order::query()->count(),
        ];
    }
}
