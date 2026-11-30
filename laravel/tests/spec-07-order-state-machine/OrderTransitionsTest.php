<?php

use App\Enums\OrderStatus as O;
use App\Enums\PaymentMethod as M;
use App\Enums\PaymentStatus as P;
use App\Enums\ShipmentStatus as S;
use App\Exceptions\Conflict;
use App\Exceptions\Forbidden;
use App\Exceptions\InvalidTransition;
use App\Exceptions\ValidationFailed;
use App\Services\Orders\TransitionContext as Ctx;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Tests\Support\OrderStateHelpers;

/*
| Spec 12 tests 1, 2, 3, 11, 12, 13: every edge of 07-order-state-machine 5.21 has its own test, every forbidden pair
| from 5.21.10 is refused with all three statuses untouched, one status never moves another, and every applied
| transition leaves one history row and one audit row.
*/

uses(RefreshDatabase::class, OrderStateHelpers::class);

// ---- 5.21.1 / 5.21.3: order edges -------------------------------------------------------------------------------

it('confirms a bKash order once the payment is verified (5.21.1)', function () {
    [$order] = $this->makeOrder(order: O::PENDING_CONFIRMATION, payment: P::PAID_VERIFIED);

    $result = $this->machine()->transitionOrderStatus($order->id, O::CONFIRMED, $this->asAdmin());

    expect($result->order_status)->toBe(O::CONFIRMED)->and($result->payment_status)->toBe(P::PAID_VERIFIED);
});

it('confirms a COD order with the payment still pending collection (5.21.3)', function () {
    [$order] = $this->makeOrder(M::COD, O::COD_VERIFICATION_PENDING, P::PENDING_COLLECTION);

    $result = $this->machine()->transitionOrderStatus($order->id, O::CONFIRMED, $this->asAdmin());

    expect($result->order_status)->toBe(O::CONFIRMED)->and($result->payment_status)->toBe(P::PENDING_COLLECTION);
});

it('moves a confirmed order into processing', function (M $method) {
    [$order] = $this->makeOrder($method, O::CONFIRMED, $method === M::BKASH ? P::PAID_VERIFIED : P::PENDING_COLLECTION);

    expect($this->machine()->transitionOrderStatus($order->id, O::PROCESSING, $this->asAdmin())->order_status)->toBe(O::PROCESSING);
})->with([M::BKASH, M::COD]);

it('delivers a processing order only as the system, once the shipment is delivered', function () {
    [$order] = $this->makeOrder(order: O::PROCESSING, payment: P::PAID_VERIFIED, shipment: S::DELIVERED);

    expect($this->machine()->transitionOrderStatus($order->id, O::DELIVERED, Ctx::system())->order_status)->toBe(O::DELIVERED);
});

it('returns a processing order as the system when the shipment came back', function () {
    [$order] = $this->makeOrder(order: O::PROCESSING, payment: P::PAID_VERIFIED, shipment: S::RETURNED);

    expect($this->machine()->transitionOrderStatus($order->id, O::RETURNED, Ctx::system('Courier returned the parcel'))->order_status)->toBe(O::RETURNED);
});

it('lets staff record a documented manual return, with a reason', function () {
    [$order] = $this->makeOrder(order: O::PROCESSING, payment: P::PAID_VERIFIED, shipment: S::IN_TRANSIT);

    $result = $this->machine()->transitionOrderStatus($order->id, O::RETURNED, $this->asAdmin('Customer refused at the door'));

    expect($result->order_status)->toBe(O::RETURNED);
});

it('cancels from every cancellable state (5.21.7)', function (M $method, O $from, P $payment) {
    [$order] = $this->makeOrder($method, $from, $payment);

    $result = $this->machine()->transitionOrderStatus($order->id, O::CANCELLED, $this->asAdmin('Customer changed their mind'));

    expect($result->order_status)->toBe(O::CANCELLED)
        ->and($result->cancellation_reason)->toBe('Customer changed their mind')
        ->and($result->cancelled_by)->toBe($this->admin()->id)
        ->and($result->cancelled_at)->not->toBeNull();
})->with([
    'bKash pending' => [M::BKASH, O::PENDING_CONFIRMATION, P::PENDING_VERIFICATION],
    'COD pending' => [M::COD, O::COD_VERIFICATION_PENDING, P::PENDING_COLLECTION],
    'bKash confirmed' => [M::BKASH, O::CONFIRMED, P::PAID_VERIFIED],
    'COD confirmed' => [M::COD, O::CONFIRMED, P::PENDING_COLLECTION],
    'bKash processing' => [M::BKASH, O::PROCESSING, P::PAID_VERIFIED],
    'COD processing' => [M::COD, O::PROCESSING, P::PENDING_COLLECTION],
]);

// ---- 5.21.10: invalid pairs --------------------------------------------------------------------------------------

it('refuses the forbidden order transitions and leaves every status unchanged (5.21.10)', function (M $method, O $from, P $payment, O $to) {
    [$order] = $this->makeOrder($method, $from, $payment);
    $before = $this->statuses($order);

    expect(fn () => $this->machine()->transitionOrderStatus($order->id, $to, $this->asAdmin('x')))
        ->toThrow(InvalidTransition::class);

    expect($this->statuses($order))->toBe($before)->and($this->historyCount($order))->toBe(0);
})->with([
    'pending to delivered' => [M::BKASH, O::PENDING_CONFIRMATION, P::PENDING_VERIFICATION, O::DELIVERED],
    'pending to processing' => [M::BKASH, O::PENDING_CONFIRMATION, P::PENDING_VERIFICATION, O::PROCESSING],
    'confirmed to delivered' => [M::BKASH, O::CONFIRMED, P::PAID_VERIFIED, O::DELIVERED],
    'delivered to cancelled' => [M::BKASH, O::DELIVERED, P::PAID_VERIFIED, O::CANCELLED],
    'delivered to returned (no such edge in v1)' => [M::BKASH, O::DELIVERED, P::PAID_VERIFIED, O::RETURNED],
    'cancelled to confirmed' => [M::BKASH, O::CANCELLED, P::PENDING_VERIFICATION, O::CONFIRMED],
    'returned to processing' => [M::BKASH, O::RETURNED, P::PAID_VERIFIED, O::PROCESSING],
    'COD pending to a bKash-only confirm path' => [M::COD, O::COD_VERIFICATION_PENDING, P::PENDING_COLLECTION, O::PROCESSING],
    'bKash cannot use the COD pending status' => [M::BKASH, O::COD_VERIFICATION_PENDING, P::PENDING_VERIFICATION, O::CONFIRMED],
    'COD cannot use the bKash pending status' => [M::COD, O::PENDING_CONFIRMATION, P::PENDING_COLLECTION, O::CONFIRMED],
]);

it('refuses invalid payment and shipment transitions the same way', function () {
    [$order] = $this->makeOrder(order: O::PENDING_CONFIRMATION, payment: P::PENDING_VERIFICATION);
    $before = $this->statuses($order);

    expect(fn () => $this->machine()->transitionPaymentStatus($order->id, P::PAID_COLLECTED, $this->asAdmin()))->toThrow(InvalidTransition::class)
        ->and(fn () => $this->machine()->transitionShipmentStatus($order->id, S::DELIVERED, Ctx::system()))->toThrow(InvalidTransition::class)
        ->and($this->statuses($order))->toBe($before);
});

it('has no order status for shipment states, so SHIPPED and OUT_FOR_DELIVERY cannot be requested (acceptance 3)', function () {
    expect(O::tryFrom('SHIPPED'))->toBeNull()
        ->and(O::tryFrom('OUT_FOR_DELIVERY'))->toBeNull()
        ->and(O::tryFrom('IN_TRANSIT'))->toBeNull();
});

it('does not confirm a bKash order whose payment is not verified, and does after it is (acceptance 4)', function () {
    [$order] = $this->makeOrder(order: O::PENDING_CONFIRMATION, payment: P::PENDING_VERIFICATION);

    expect(fn () => $this->machine()->transitionOrderStatus($order->id, O::CONFIRMED, $this->asAdmin()))
        ->toThrow(Conflict::class)
        ->and(fn () => $this->machine()->transitionOrderStatus($order->id, O::CONFIRMED, $this->asAdmin()))
        ->toThrow(fn (Conflict $e) => expect($e->clientCode())->toBe('TRANSITION_PRECONDITION_FAILED'));

    $this->machine()->transitionPaymentStatus($order->id, P::PAID_VERIFIED, $this->asAdmin());

    expect($this->machine()->transitionOrderStatus($order->id, O::CONFIRMED, $this->asAdmin())->order_status)->toBe(O::CONFIRMED);
});

it('refuses a delivery while the shipment has not been delivered', function () {
    [$order] = $this->makeOrder(order: O::PROCESSING, payment: P::PAID_VERIFIED, shipment: S::IN_TRANSIT);

    expect(fn () => $this->machine()->transitionOrderStatus($order->id, O::DELIVERED, Ctx::system()))
        ->toThrow(fn (Conflict $e) => expect($e->clientCode())->toBe('TRANSITION_PRECONDITION_FAILED'));
});

// ---- payment edges (5.21.2, 5.21.3) ------------------------------------------------------------------------------

it('verifies a bKash payment without touching the order status', function () {
    [$order] = $this->makeOrder(order: O::PENDING_CONFIRMATION, payment: P::PENDING_VERIFICATION);

    $result = $this->machine()->transitionPaymentStatus($order->id, P::PAID_VERIFIED, $this->asAdmin());

    expect($result->payment_status)->toBe(P::PAID_VERIFIED)->and($result->order_status)->toBe(O::PENDING_CONFIRMATION);
});

it('rejects a payment with a reason and records the reason, time and user; the order is not cancelled (5.21.2)', function () {
    [$order] = $this->makeOrder(order: O::PENDING_CONFIRMATION, payment: P::PENDING_VERIFICATION);

    $result = $this->machine()->transitionPaymentStatus($order->id, P::REJECTED, $this->asAdmin('Amount does not match'));

    expect($result->payment_status)->toBe(P::REJECTED)
        ->and($result->order_status)->toBe(O::PENDING_CONFIRMATION)
        ->and($result->last_payment_rejected_at)->not->toBeNull();

    $row = DB::table('order_status_history')->where('order_id', $order->id)->where('status_field', 'payment_status')->first();
    expect($row->reason)->toBe('Amount does not match')->and($row->actor_user_id)->toBe($this->admin()->id)->and($row->created_at)->not->toBeNull();
});

it('needs a reason to reject a payment (REASON_REQUIRED, 400)', function () {
    [$order] = $this->makeOrder(order: O::PENDING_CONFIRMATION, payment: P::PENDING_VERIFICATION);

    expect(fn () => $this->machine()->transitionPaymentStatus($order->id, P::REJECTED, $this->asAdmin('   ')))
        ->toThrow(fn (ValidationFailed $e) => expect($e->clientCode())->toBe('REASON_REQUIRED')->and($e->status())->toBe(400));

    expect($this->statuses($order)['payment'])->toBe('PENDING_VERIFICATION');
});

it('needs a reason to cancel', function () {
    [$order] = $this->makeOrder(order: O::PENDING_CONFIRMATION, payment: P::PENDING_VERIFICATION);

    expect(fn () => $this->machine()->transitionOrderStatus($order->id, O::CANCELLED, $this->asAdmin()))
        ->toThrow(fn (ValidationFailed $e) => expect($e->clientCode())->toBe('REASON_REQUIRED'));
    expect($this->statuses($order)['order'])->toBe('PENDING_CONFIRMATION');
});

it('runs reject, resubmit, reject, resubmit, verify with the order status constant throughout (5.21.2)', function () {
    [$order] = $this->makeOrder(order: O::PENDING_CONFIRMATION, payment: P::PENDING_VERIFICATION);

    foreach (['Wrong amount', 'Transaction not found'] as $reason) {
        $this->machine()->transitionPaymentStatus($order->id, P::REJECTED, $this->asAdmin($reason));
        expect($this->statuses($order))->toMatchArray(['order' => 'PENDING_CONFIRMATION', 'payment' => 'REJECTED']);

        $this->machine()->transitionPaymentStatus($order->id, P::PENDING_VERIFICATION, Ctx::customer('Customer resubmitted'));
        expect($this->statuses($order))->toMatchArray(['order' => 'PENDING_CONFIRMATION', 'payment' => 'PENDING_VERIFICATION']);
    }

    $this->machine()->transitionPaymentStatus($order->id, P::PAID_VERIFIED, $this->asAdmin());

    $payments = DB::table('order_status_history')->where('order_id', $order->id)->where('status_field', 'payment_status')->orderBy('created_at')->orderBy('id')->pluck('new_status')->all();
    expect($payments)->toBe(['REJECTED', 'PENDING_VERIFICATION', 'REJECTED', 'PENDING_VERIFICATION', 'PAID_VERIFIED'])
        ->and(DB::table('order_status_history')->where('order_id', $order->id)->where('status_field', 'order_status')->count())->toBe(0);
});

it('settles a COD collection manually, or rejects it after delivery while DELIVERED stays (5.21.3)', function () {
    [$collected] = $this->makeOrder(M::COD, O::DELIVERED, P::PENDING_COLLECTION, S::DELIVERED);
    [$failed] = $this->makeOrder(M::COD, O::DELIVERED, P::PENDING_COLLECTION, S::DELIVERED);

    expect($this->machine()->transitionPaymentStatus($collected->id, P::PAID_COLLECTED, $this->asAdmin())->payment_status)->toBe(P::PAID_COLLECTED);

    $result = $this->machine()->transitionPaymentStatus($failed->id, P::REJECTED, $this->asAdmin('Customer never paid'));
    expect($result->payment_status)->toBe(P::REJECTED)->and($result->order_status)->toBe(O::DELIVERED);
});

it('lets the courier sync mark a COD payment collected', function () {
    [$order] = $this->makeOrder(M::COD, O::DELIVERED, P::PENDING_COLLECTION, S::DELIVERED);

    expect($this->machine()->transitionPaymentStatus($order->id, P::PAID_COLLECTED, Ctx::system())->payment_status)->toBe(P::PAID_COLLECTED);
});

it('refuses to review the payment of an order that is no longer pending', function () {
    [$order] = $this->makeOrder(order: O::CANCELLED, payment: P::PENDING_VERIFICATION);

    expect(fn () => $this->machine()->transitionPaymentStatus($order->id, P::PAID_VERIFIED, $this->asAdmin()))->toThrow(Conflict::class);
});

// ---- shipment edges (5.21.4 to 5.21.6) ---------------------------------------------------------------------------

it('walks every shipment edge', function (S $from, S $to, string $actor) {
    [$order] = $this->makeOrder(order: O::CONFIRMED, payment: P::PAID_VERIFIED, shipment: $from);
    $ctx = $actor === 'user' ? $this->asAdmin() : Ctx::system();

    expect($this->machine()->transitionShipmentStatus($order->id, $to, $ctx))->not->toBeNull()
        ->and($this->statuses($order)['shipment'])->toBe($to->value);
})->with([
    'not created to creating' => [S::NOT_CREATED, S::CREATING, 'user'],
    'creating to created' => [S::CREATING, S::CREATED, 'system'],
    'creating to creation failed' => [S::CREATING, S::CREATION_FAILED, 'system'],
    'creation failed to creating' => [S::CREATION_FAILED, S::CREATING, 'user'],
    'created to shipped' => [S::CREATED, S::SHIPPED, 'user'],
    'shipped to in transit' => [S::SHIPPED, S::IN_TRANSIT, 'system'],
    'in transit to out for delivery' => [S::IN_TRANSIT, S::OUT_FOR_DELIVERY, 'system'],
    'out for delivery to failed' => [S::OUT_FOR_DELIVERY, S::DELIVERY_FAILED, 'system'],
    'failed to in transit (retry, staff)' => [S::DELIVERY_FAILED, S::IN_TRANSIT, 'user'],
    'failed to in transit (retry, courier)' => [S::DELIVERY_FAILED, S::IN_TRANSIT, 'system'],
]);

it('leaves the order at PROCESSING while the parcel moves (5.21.4)', function () {
    [$order] = $this->makeOrder(order: O::PROCESSING, payment: P::PAID_VERIFIED, shipment: S::CREATED);

    $this->machine()->transitionShipmentStatus($order->id, S::SHIPPED, $this->asAdmin());
    $this->machine()->transitionShipmentStatus($order->id, S::IN_TRANSIT, Ctx::system());
    $this->machine()->transitionShipmentStatus($order->id, S::OUT_FOR_DELIVERY, Ctx::system());

    expect($this->statuses($order))->toMatchArray(['order' => 'PROCESSING', 'shipment' => 'OUT_FOR_DELIVERY']);
});

it('keeps the error, time and courier of a failed creation and cascades nowhere (5.21.5)', function () {
    [$order] = $this->makeOrder(order: O::PROCESSING, payment: P::PAID_VERIFIED, shipment: S::CREATING);

    $this->machine()->transitionShipmentStatus($order->id, S::CREATION_FAILED, Ctx::system(null, ['courier' => 'PATHAO', 'error' => 'Invalid area']));

    $shipment = DB::table('shipments')->where('order_id', $order->id)->first();
    expect($this->statuses($order))->toMatchArray(['order' => 'PROCESSING', 'payment' => 'PAID_VERIFIED', 'shipment' => 'CREATION_FAILED'])
        ->and($shipment->courier_error)->toBe('Invalid area')
        ->and($shipment->last_error_courier)->toBe('PATHAO')
        ->and($shipment->courier_error_at)->not->toBeNull();
});

it('does not cancel a confirmed order or reject a verified payment on a failure (5.21.5, 5.21.6)', function (S $from, S $failure) {
    [$order] = $this->makeOrder(order: O::PROCESSING, payment: P::PAID_VERIFIED, shipment: $from);

    $this->machine()->transitionShipmentStatus($order->id, $failure, Ctx::system());

    expect($this->statuses($order))->toMatchArray(['order' => 'PROCESSING', 'payment' => 'PAID_VERIFIED']);
})->with([
    [S::CREATING, S::CREATION_FAILED],
    [S::OUT_FOR_DELIVERY, S::DELIVERY_FAILED],
]);

it('cascades a delivered shipment into the order, and a COD payment stays pending collection (5.21.3, 5.21.4)', function () {
    [$order] = $this->makeOrder(M::COD, O::PROCESSING, P::PENDING_COLLECTION, S::OUT_FOR_DELIVERY);

    $result = $this->machine()->transitionShipmentStatus($order->id, S::DELIVERED, Ctx::system());

    expect($result->order_status)->toBe(O::DELIVERED)
        ->and($result->payment_status)->toBe(P::PENDING_COLLECTION)
        ->and($this->machine()->hasCodCollectionDiscrepancy($result))->toBeTrue()
        ->and(Schema::hasColumn('orders', 'cod_collection_discrepancy'))->toBeFalse();
});

it('shows no discrepancy for a bKash order, nor for a collected COD order', function () {
    [$bkash] = $this->makeOrder(order: O::DELIVERED, payment: P::PAID_VERIFIED, shipment: S::DELIVERED);
    [$cod] = $this->makeOrder(M::COD, O::DELIVERED, P::PAID_COLLECTED, S::DELIVERED);

    expect($this->machine()->hasCodCollectionDiscrepancy($bkash))->toBeFalse()
        ->and($this->machine()->hasCodCollectionDiscrepancy($cod))->toBeFalse();
});

it('runs the delivery failure, retry and return path with an atomic RETURNED cascade (5.21.6)', function () {
    [$order, $variant] = $this->makeOrder(order: O::PENDING_CONFIRMATION, payment: P::PAID_VERIFIED, quantity: 3, stock: 10);
    $this->machine()->transitionOrderStatus($order->id, O::CONFIRMED, $this->asAdmin());
    $this->machine()->transitionOrderStatus($order->id, O::PROCESSING, $this->asAdmin());
    expect($this->stock($variant))->toBe(7);

    $this->forceShipment($order, S::OUT_FOR_DELIVERY);

    $this->machine()->transitionShipmentStatus($order->id, S::DELIVERY_FAILED, Ctx::system());
    expect($this->statuses($order))->toMatchArray(['order' => 'PROCESSING', 'shipment' => 'DELIVERY_FAILED']);

    $this->machine()->transitionShipmentStatus($order->id, S::IN_TRANSIT, $this->asAdmin());
    $this->machine()->transitionShipmentStatus($order->id, S::OUT_FOR_DELIVERY, Ctx::system());
    $this->machine()->transitionShipmentStatus($order->id, S::DELIVERY_FAILED, Ctx::system());

    $result = $this->machine()->transitionShipmentStatus($order->id, S::RETURNED, Ctx::system());

    expect($result->order_status)->toBe(O::RETURNED)->and($this->statuses($order)['shipment'])->toBe('RETURNED')
        ->and($this->stock($variant))->toBe(10);
});

it('rolls the shipment write back when the order cascade fails (5.21.6 atomicity)', function () {
    [$order] = $this->makeOrder(order: O::PROCESSING, payment: P::PAID_VERIFIED, shipment: S::OUT_FOR_DELIVERY);
    // Fail after the order write: the history row of the order cascade cannot be saved.
    Event::listen('eloquent.creating: '.App\Models\OrderStatusHistory::class, function ($history) {
        if ($history->new_status === 'DELIVERED') {
            throw new RuntimeException('forced failure of the order cascade');
        }
    });

    expect(fn () => $this->machine()->transitionShipmentStatus($order->id, S::DELIVERED, Ctx::system()))->toThrow(RuntimeException::class);

    expect($this->statuses($order))->toMatchArray(['order' => 'PROCESSING', 'shipment' => 'OUT_FOR_DELIVERY']);
});

// ---- independence, audit, authorisation -------------------------------------------------------------------------

it('changes one status kind and leaves the other two untouched (5.21.11)', function () {
    [$order] = $this->makeOrder(order: O::PENDING_CONFIRMATION, payment: P::PENDING_VERIFICATION, shipment: S::NOT_CREATED);

    $this->machine()->transitionPaymentStatus($order->id, P::PAID_VERIFIED, $this->asAdmin());
    expect($this->statuses($order))->toBe(['order' => 'PENDING_CONFIRMATION', 'payment' => 'PAID_VERIFIED', 'shipment' => 'NOT_CREATED']);

    $this->machine()->transitionOrderStatus($order->id, O::CONFIRMED, $this->asAdmin());
    expect($this->statuses($order))->toBe(['order' => 'CONFIRMED', 'payment' => 'PAID_VERIFIED', 'shipment' => 'NOT_CREATED']);

    $this->machine()->transitionShipmentStatus($order->id, S::CREATING, $this->asAdmin());
    expect($this->statuses($order))->toBe(['order' => 'CONFIRMED', 'payment' => 'PAID_VERIFIED', 'shipment' => 'CREATING']);
});

it('writes exactly one history row and one audit row per transition, with the actor and the reason (5.21.11)', function () {
    [$order] = $this->makeOrder(order: O::PENDING_CONFIRMATION, payment: P::PENDING_VERIFICATION);

    $this->machine()->transitionOrderStatus($order->id, O::CANCELLED, $this->asAdmin('Out of stock'));

    $history = DB::table('order_status_history')->where('order_id', $order->id)->get();
    expect($history)->toHaveCount(1);
    expect($history[0])->toMatchObject([
        'status_field' => 'order_status', 'previous_status' => 'PENDING_CONFIRMATION', 'new_status' => 'CANCELLED',
        'reason' => 'Out of stock', 'actor_user_id' => $this->admin()->id, 'actor_type' => 'USER',
    ]);
    expect($history[0]->created_at)->not->toBeNull();

    $audit = DB::table('audit_logs')->where('entity_id', $order->id)->where('action', 'order_status_change')->get();
    expect($audit)->toHaveCount(1)->and($audit[0]->reason)->toBe('Out of stock');
});

it('writes no history when a transition is refused', function () {
    [$order] = $this->makeOrder(order: O::DELIVERED, payment: P::PAID_VERIFIED);

    try {
        $this->machine()->transitionOrderStatus($order->id, O::CANCELLED, $this->asAdmin('x'));
    } catch (InvalidTransition) {
    }

    expect($this->historyCount($order))->toBe(0)
        ->and(DB::table('audit_logs')->where('entity_id', $order->id)->count())->toBe(0);
});

it('refuses a Manager who lacks an assignable permission, and allows the same one with it (5.21.9)', function (string $key, O $from, Closure $act) {
    [$order] = $this->makeOrder(order: $from, payment: P::PAID_VERIFIED);
    $without = $this->managerWith();
    $with = $this->managerWith($key);

    expect(fn () => $act($this->machine(), $order, $without))->toThrow(Forbidden::class);
    expect($this->statuses($order)['order'])->toBe($from->value)->and($this->historyCount($order))->toBe(0);

    $act($this->machine(), $order, $with);
    expect($this->historyCount($order))->toBe(1);
})->with([
    'order.cancel' => ['order.cancel', O::PENDING_CONFIRMATION, fn ($m, $o, $u) => $m->transitionOrderStatus($o->id, O::CANCELLED, Ctx::user($u, 'Customer request'))],
    'order.update (start processing)' => ['order.update', O::CONFIRMED, fn ($m, $o, $u) => $m->transitionOrderStatus($o->id, O::PROCESSING, Ctx::user($u))],
]);

it('lets a Manager use the permissions every Manager holds by default, and refuses a user with none', function () {
    [$order] = $this->makeOrder(order: O::PENDING_CONFIRMATION, payment: P::PENDING_VERIFICATION);
    $manager = $this->managerWith();

    $this->machine()->transitionPaymentStatus($order->id, P::PAID_VERIFIED, Ctx::user($manager));
    $this->machine()->transitionOrderStatus($order->id, O::CONFIRMED, Ctx::user($manager));
    $this->machine()->transitionShipmentStatus($order->id, S::CREATING, Ctx::user($manager));

    expect($this->statuses($order))->toBe(['order' => 'CONFIRMED', 'payment' => 'PAID_VERIFIED', 'shipment' => 'CREATING']);

    $customerLogin = App\Models\User::factory()->customer()->create();
    [$other] = $this->makeOrder(order: O::PENDING_CONFIRMATION, payment: P::PAID_VERIFIED);
    expect(fn () => $this->machine()->transitionOrderStatus($other->id, O::CONFIRMED, Ctx::user($customerLogin)))->toThrow(Forbidden::class);
});

it('accepts either shipment.retry or shipment.courier.change for a retry after a failed creation', function (string $key) {
    [$order] = $this->makeOrder(order: O::PROCESSING, payment: P::PAID_VERIFIED, shipment: S::CREATION_FAILED);

    $this->machine()->transitionShipmentStatus($order->id, S::CREATING, Ctx::user($this->managerWith($key)));

    expect($this->statuses($order)['shipment'])->toBe('CREATING');
})->with(['shipment.retry', 'shipment.courier.change']);

it('keeps actor types apart: a user cannot make a system transition, nor the system a user one (5.21.9)', function () {
    [$order] = $this->makeOrder(order: O::PROCESSING, payment: P::PAID_VERIFIED, shipment: S::DELIVERED);

    expect(fn () => $this->machine()->transitionOrderStatus($order->id, O::DELIVERED, $this->asAdmin()))->toThrow(Forbidden::class);
    expect($this->statuses($order)['order'])->toBe('PROCESSING');
    expect($this->machine()->transitionOrderStatus($order->id, O::DELIVERED, Ctx::system())->order_status)->toBe(O::DELIVERED);

    [$pending] = $this->makeOrder(order: O::PENDING_CONFIRMATION, payment: P::PAID_VERIFIED);
    expect(fn () => $this->machine()->transitionOrderStatus($pending->id, O::CONFIRMED, Ctx::system()))->toThrow(Forbidden::class)
        ->and(fn () => $this->machine()->transitionPaymentStatus($pending->id, P::PAID_VERIFIED, Ctx::customer()))->toThrow(InvalidTransition::class);

    [$sync] = $this->makeOrder(order: O::PROCESSING, payment: P::PAID_VERIFIED, shipment: S::CREATED);
    expect(fn () => $this->machine()->transitionShipmentStatus($sync->id, S::SHIPPED, Ctx::system()))->toThrow(Forbidden::class);
});

it('lets only the customer resubmit a rejected payment', function () {
    [$order] = $this->makeOrder(order: O::PENDING_CONFIRMATION, payment: P::REJECTED);

    expect(fn () => $this->machine()->transitionPaymentStatus($order->id, P::PENDING_VERIFICATION, $this->asAdmin()))->toThrow(Forbidden::class);
    $result = $this->machine()->transitionPaymentStatus($order->id, P::PENDING_VERIFICATION, Ctx::customer('Customer resubmitted'));

    expect($result->payment_status)->toBe(P::PENDING_VERIFICATION);
    expect(DB::table('order_status_history')->where('order_id', $order->id)->value('actor_type'))->toBe('SYSTEM');
});

it('behaves the same for a guest order and a registered order (5.21)', function () {
    $outcomes = [];
    foreach ([App\Models\Customer::factory()->create(), App\Models\Customer::factory()->registered()->create()] as $customer) {
        [$order] = $this->makeOrder(order: O::PENDING_CONFIRMATION, payment: P::PENDING_VERIFICATION, attributes: ['customer_id' => $customer->id]);
        $this->machine()->transitionPaymentStatus($order->id, P::PAID_VERIFIED, $this->asAdmin());
        $this->machine()->transitionOrderStatus($order->id, O::CONFIRMED, $this->asAdmin());
        $this->machine()->transitionOrderStatus($order->id, O::PROCESSING, $this->asAdmin());
        $this->machine()->transitionOrderStatus($order->id, O::CANCELLED, $this->asAdmin('x'));
        $outcomes[] = [$this->statuses($order), $this->historyCount($order)];
    }

    expect($outcomes[0])->toBe($outcomes[1]);
});

it('throws NotFound for an unknown order', function () {
    expect(fn () => $this->machine()->transitionOrderStatus((string) Illuminate\Support\Str::uuid(), O::CONFIRMED, $this->asAdmin()))
        ->toThrow(App\Exceptions\NotFound::class);
});
