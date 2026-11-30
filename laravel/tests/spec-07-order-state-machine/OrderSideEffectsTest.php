<?php

use App\Contracts\CourierCancellationPort;
use App\Enums\OrderStatus as O;
use App\Enums\PaymentMethod as M;
use App\Enums\PaymentStatus as P;
use App\Enums\ShipmentStatus as S;
use App\Events\OrderConfirmed;
use App\Exceptions\Conflict;
use App\Exceptions\NotImplemented;
use App\Models\Coupon;
use App\Models\CouponUsage;
use App\Models\Shipment;
use App\Services\Orders\CourierCancellation;
use App\Services\Orders\TransitionContext as Ctx;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Tests\Support\OrderStateHelpers;

/*
| Spec 12 tests 8 to 10, 14 to 17: stock moves at CONFIRMED and comes back by one uniform rule, a coupon is never
| given back, the courier must cancel a live parcel first, the Purchase hook fires once after commit, and the trigger
| marker never outlives a transition.
*/

uses(RefreshDatabase::class, OrderStateHelpers::class);

// ---- stock (05-admin-operations 5.1) ------------------------------------------------------------------------------

it('takes the stock when the order is confirmed', function () {
    [$order, $variant] = $this->makeOrder(order: O::PENDING_CONFIRMATION, payment: P::PAID_VERIFIED, quantity: 3, stock: 10);

    $this->machine()->transitionOrderStatus($order->id, O::CONFIRMED, $this->asAdmin());

    expect($this->stock($variant))->toBe(7);
});

it('refuses to confirm an order the stock cannot cover, naming the variant, and changes nothing (acceptance 10)', function () {
    [$order, $variant] = $this->makeOrder(order: O::PENDING_CONFIRMATION, payment: P::PAID_VERIFIED, quantity: 5, stock: 3);

    try {
        $this->machine()->transitionOrderStatus($order->id, O::CONFIRMED, $this->asAdmin());
        $this->fail('Expected INSUFFICIENT_STOCK');
    } catch (Conflict $e) {
        expect($e->clientCode())->toBe('INSUFFICIENT_STOCK')->and($e->details()[0]['field'])->toBe($variant->id);
    }

    expect($this->stock($variant))->toBe(3)
        ->and($this->statuses($order)['order'])->toBe('PENDING_CONFIRMATION')
        ->and($this->historyCount($order))->toBe(0);
});

it('rolls back every line when one line of the order is short', function () {
    [$order, $first] = $this->makeOrder(order: O::PENDING_CONFIRMATION, payment: P::PAID_VERIFIED, quantity: 2, stock: 10);
    $short = App\Models\ProductVariant::factory()->create(['stock_quantity' => 1]);
    App\Models\OrderItem::factory()->create(['order_id' => $order->id, 'product_variant_id' => $short->id, 'product_id' => $short->product_id, 'quantity' => 4, 'line_total' => '2000.00']);

    expect(fn () => $this->machine()->transitionOrderStatus($order->id, O::CONFIRMED, $this->asAdmin()))->toThrow(Conflict::class);

    expect($this->stock($first))->toBe(10)->and($this->stock($short))->toBe(1);
});

it('puts the stock back on cancellation after confirmation, from CONFIRMED and from PROCESSING', function (O $from) {
    [$order, $variant] = $this->makeOrder(order: O::PENDING_CONFIRMATION, payment: P::PAID_VERIFIED, quantity: 4, stock: 10);
    $this->machine()->transitionOrderStatus($order->id, O::CONFIRMED, $this->asAdmin());
    if ($from === O::PROCESSING) {
        $this->machine()->transitionOrderStatus($order->id, O::PROCESSING, $this->asAdmin());
    }
    expect($this->stock($variant))->toBe(6);

    $this->machine()->transitionOrderStatus($order->id, O::CANCELLED, $this->asAdmin('Customer cancelled'));

    expect($this->stock($variant))->toBe(10);
})->with([O::CONFIRMED, O::PROCESSING]);

it('restores nothing when an order is cancelled before it was ever confirmed (5.1)', function (M $method, O $from, P $payment) {
    [$order, $variant] = $this->makeOrder($method, $from, $payment, quantity: 4, stock: 10);

    $this->machine()->transitionOrderStatus($order->id, O::CANCELLED, $this->asAdmin('Changed mind'));

    expect($this->stock($variant))->toBe(10)
        ->and(DB::table('audit_logs')->where('entity_type', 'product_variant')->where('entity_id', $variant->id)->count())->toBe(0);
})->with([
    [M::BKASH, O::PENDING_CONFIRMATION, P::PENDING_VERIFICATION],
    [M::COD, O::COD_VERIFICATION_PENDING, P::PENDING_COLLECTION],
]);

it('restores the stock when a processing order is returned manually (5.1 uniform rule)', function () {
    [$order, $variant] = $this->makeOrder(order: O::PENDING_CONFIRMATION, payment: P::PAID_VERIFIED, quantity: 2, stock: 10);
    $this->machine()->transitionOrderStatus($order->id, O::CONFIRMED, $this->asAdmin());
    $this->machine()->transitionOrderStatus($order->id, O::PROCESSING, $this->asAdmin());

    $this->machine()->transitionOrderStatus($order->id, O::RETURNED, $this->asAdmin('Customer sent it back'));

    expect($this->stock($variant))->toBe(10);
});

it('does not restore stock a second time: a cancelled order cannot be returned', function () {
    [$order, $variant] = $this->makeOrder(order: O::PENDING_CONFIRMATION, payment: P::PAID_VERIFIED, quantity: 2, stock: 10);
    $this->machine()->transitionOrderStatus($order->id, O::CONFIRMED, $this->asAdmin());
    $this->machine()->transitionOrderStatus($order->id, O::CANCELLED, $this->asAdmin('x'));

    expect(fn () => $this->machine()->transitionOrderStatus($order->id, O::RETURNED, $this->asAdmin('x')))->toThrow(App\Exceptions\InvalidTransition::class);
    expect($this->stock($variant))->toBe(10);
});

// ---- coupon (10-coupon-discount 8.27) -----------------------------------------------------------------------------

it('never gives a coupon redemption back on cancellation or return (8.27)', function (O $to) {
    [$order] = $this->makeOrder(order: O::PENDING_CONFIRMATION, payment: P::PAID_VERIFIED);
    $coupon = Coupon::factory()->create(['usage_count' => 1]);
    $usage = CouponUsage::factory()->create(['coupon_id' => $coupon->id, 'order_id' => $order->id, 'customer_id' => $order->customer_id]);
    $this->machine()->transitionOrderStatus($order->id, O::CONFIRMED, $this->asAdmin());
    $this->machine()->transitionOrderStatus($order->id, O::PROCESSING, $this->asAdmin());

    $this->machine()->transitionOrderStatus($order->id, $to, $this->asAdmin('Reason'));

    expect((int) $coupon->fresh()->usage_count)->toBe(1)
        ->and(CouponUsage::query()->whereKey($usage->id)->exists())->toBeTrue();
})->with([O::CANCELLED, O::RETURNED]);

// ---- courier cancellation (5.21.7) --------------------------------------------------------------------------------

it('fails closed when a courier shipment exists and no courier port is installed (501)', function () {
    [$order] = $this->makeOrder(order: O::PROCESSING, payment: P::PAID_VERIFIED, shipment: S::CREATED);
    // The real port is bound by the app since spec 14; remove it to prove the state machine still fails closed.
    unset($this->app[CourierCancellationPort::class]);

    try {
        $this->machine()->transitionOrderStatus($order->id, O::CANCELLED, $this->asAdmin('Customer request'));
        $this->fail('Expected COURIER_CANCELLATION_UNAVAILABLE');
    } catch (NotImplemented $e) {
        expect($e->status())->toBe(501)->and($e->clientCode())->toBe('COURIER_CANCELLATION_UNAVAILABLE');
    }

    expect($this->statuses($order)['order'])->toBe('PROCESSING');
});

it('blocks the cancellation when the courier cannot cancel the parcel (409)', function () {
    [$order, $variant] = $this->makeOrder(order: O::PENDING_CONFIRMATION, payment: P::PAID_VERIFIED, shipment: S::NOT_CREATED, stock: 10, quantity: 2);
    $this->machine()->transitionOrderStatus($order->id, O::CONFIRMED, $this->asAdmin());
    $this->machine()->transitionOrderStatus($order->id, O::PROCESSING, $this->asAdmin());
    $this->forceShipment($order, S::OUT_FOR_DELIVERY);
    $this->app->bind(CourierCancellationPort::class, fn () => new class implements CourierCancellationPort
    {
        public function cancel(Shipment $shipment): CourierCancellation
        {
            return CourierCancellation::failed('Parcel is already out for delivery');
        }
    });

    try {
        $this->machine()->transitionOrderStatus($order->id, O::CANCELLED, $this->asAdmin('Customer request'));
        $this->fail('Expected COURIER_CANCELLATION_FAILED');
    } catch (Conflict $e) {
        expect($e->clientCode())->toBe('COURIER_CANCELLATION_FAILED');
    }

    expect($this->statuses($order)['order'])->toBe('PROCESSING')->and($this->stock($variant))->toBe(8);
});

it('cancels the order when the courier cancelled the parcel, and calls the courier once', function () {
    [$order] = $this->makeOrder(order: O::PROCESSING, payment: P::PAID_VERIFIED, shipment: S::CREATED);
    $calls = new ArrayObject;
    $this->app->bind(CourierCancellationPort::class, fn () => new class($calls) implements CourierCancellationPort
    {
        public function __construct(private ArrayObject $calls) {}

        public function cancel(Shipment $shipment): CourierCancellation
        {
            $this->calls[] = $shipment->id;

            return CourierCancellation::ok();
        }
    });

    $result = $this->machine()->transitionOrderStatus($order->id, O::CANCELLED, $this->asAdmin('Customer request'));

    expect($result->order_status)->toBe(O::CANCELLED)->and($calls)->toHaveCount(1);
});

it('does not ask the courier when no parcel exists yet', function () {
    [$order] = $this->makeOrder(order: O::PROCESSING, payment: P::PAID_VERIFIED, shipment: S::CREATION_FAILED);

    expect($this->machine()->transitionOrderStatus($order->id, O::CANCELLED, $this->asAdmin('x'))->order_status)->toBe(O::CANCELLED);
});

// ---- Purchase hook (08-analytics-meta 6.3, 6.8) -------------------------------------------------------------------

it('emits order.confirmed once, only on the CONFIRMED write, and never on verification, cancellation or return (acceptance 30, 31)', function () {
    Event::fake([OrderConfirmed::class]);
    [$order] = $this->makeOrder(order: O::PENDING_CONFIRMATION, payment: P::PENDING_VERIFICATION);

    $this->machine()->transitionPaymentStatus($order->id, P::PAID_VERIFIED, $this->asAdmin());
    Event::assertNotDispatched(OrderConfirmed::class);

    $this->machine()->transitionOrderStatus($order->id, O::CONFIRMED, $this->asAdmin());
    Event::assertDispatchedTimes(OrderConfirmed::class, 1);
    Event::assertDispatched(OrderConfirmed::class, fn ($e) => $e->orderId === $order->id && $e->orderNumber === $order->order_number);

    $this->machine()->transitionOrderStatus($order->id, O::PROCESSING, $this->asAdmin());
    $this->machine()->transitionOrderStatus($order->id, O::CANCELLED, $this->asAdmin('x'));
    Event::assertDispatchedTimes(OrderConfirmed::class, 1);
});

it('does not emit the event when the confirmation fails for stock', function () {
    Event::fake([OrderConfirmed::class]);
    [$order] = $this->makeOrder(order: O::PENDING_CONFIRMATION, payment: P::PAID_VERIFIED, quantity: 9, stock: 1);

    expect(fn () => $this->machine()->transitionOrderStatus($order->id, O::CONFIRMED, $this->asAdmin()))->toThrow(Conflict::class);

    Event::assertNotDispatched(OrderConfirmed::class);
});

it('emits the event after the commit and survives a listener that throws (6.8)', function () {
    $seen = [];
    Event::listen(OrderConfirmed::class, function (OrderConfirmed $e) use (&$seen) {
        // The write is already visible here, because the event runs after the commit.
        $seen[] = DB::table('orders')->where('id', $e->orderId)->value('order_status');
        throw new RuntimeException('Meta is down');
    });
    [$order] = $this->makeOrder(order: O::PENDING_CONFIRMATION, payment: P::PAID_VERIFIED);

    $result = $this->machine()->transitionOrderStatus($order->id, O::CONFIRMED, $this->asAdmin());

    expect($result->order_status)->toBe(O::CONFIRMED)->and($seen)->toBe(['CONFIRMED'])
        ->and($this->statuses($order)['order'])->toBe('CONFIRMED');
});

// ---- the write guard ----------------------------------------------------------------------------------------------

it('clears the trigger marker after every transition, so a raw write right after is still refused (test 14)', function () {
    [$order] = $this->makeOrder(order: O::PENDING_CONFIRMATION, payment: P::PAID_VERIFIED);

    $this->machine()->transitionOrderStatus($order->id, O::CONFIRMED, $this->asAdmin());

    expect(DB::selectOne('SELECT @frabrilike_transition_ctx AS v')->v)->toBeNull()
        ->and(fn () => DB::update("UPDATE orders SET order_status = 'DELIVERED' WHERE id = ?", [$order->id]))
        ->toThrow(QueryException::class, 'transition service');
});

it('clears the marker even when the transition throws', function () {
    [$order] = $this->makeOrder(order: O::DELIVERED, payment: P::PAID_VERIFIED);

    try {
        $this->machine()->transitionOrderStatus($order->id, O::CANCELLED, $this->asAdmin('x'));
    } catch (Throwable) {
    }

    expect(DB::selectOne('SELECT @frabrilike_transition_ctx AS v')->v)->toBeNull()
        ->and(App\Services\Orders\OrderStateMachine::isWriting())->toBeFalse();
});

it('has no code outside the state machine that writes a status column', function () {
    $offenders = [];
    $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(app_path(), FilesystemIterator::SKIP_DOTS));
    foreach ($iterator as $file) {
        if ($file->getExtension() !== 'php' || $file->getFilename() === 'OrderStateMachine.php' || str_contains($file->getPathname(), 'LegacyImport')) {
            continue;
        }
        $code = file_get_contents($file->getPathname());
        // A status column assigned or updated, not merely read or filtered on.
        if (preg_match('/->update\(\s*\[[^\]]*[\'"](order_status|payment_status|shipment_status)[\'"]\s*=>|[\'"](order_status|payment_status|shipment_status)[\'"]\s*=>[^\n]*\)->save\(\)|->(order_status|payment_status|shipment_status)\s*=[^=]/', $code)) {
            $offenders[] = $file->getFilename();
        }
    }

    expect($offenders)->toBe([]);
});
