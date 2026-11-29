<?php

use App\Models\Order;
use App\Models\Shipment;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

/*
| Spec 23 tests required #7 / spec 12 "status-write guard": a raw status write
| outside OrderStateMachine is refused by the database (SQLSTATE 45000). The
| state machine itself is Step 15; here the session variable it will set is set
| by hand, and always cleared again (it lives for the whole connection).
|
| If the host refused CREATE TRIGGER (spec 23 H-3), the migration only logs a
| warning; these tests are then skipped, loudly, and the Step 15 fallback guard
| is the protection.
*/

uses(RefreshDatabase::class);

beforeEach(function () {
    $triggers = collect(DB::select('SHOW TRIGGERS'))->pluck('Trigger')->all();
    if (! in_array('orders_status_write_guard', $triggers, true) || ! in_array('shipments_status_write_guard', $triggers, true)) {
        $this->markTestSkipped('Status-write guard triggers are missing (CREATE TRIGGER refused, spec 23 H-3).');
    }
});

function withTransitionContext(Closure $write): void
{
    DB::statement('SET @frabrilike_transition_ctx = 1');
    try {
        $write();
    } finally {
        DB::statement('SET @frabrilike_transition_ctx = NULL');
    }
}

it('refuses a raw status write on orders', function (string $column, string $value) {
    $order = Order::factory()->create();

    expect(fn () => DB::table('orders')->where('id', $order->id)->update([$column => $value]))
        ->toThrow(QueryException::class, 'status columns may only be written by the transition service');

    expect(DB::table('orders')->where('id', $order->id)->value($column))->toBe($order->getRawOriginal($column));
})->with([
    'order_status' => ['order_status', 'DELIVERED'],
    'payment_status' => ['payment_status', 'PAID_VERIFIED'],
]);

it('refuses a raw shipment_status write', function () {
    $shipment = Shipment::factory()->create();

    expect(fn () => DB::table('shipments')->where('id', $shipment->id)->update(['shipment_status' => 'DELIVERED']))
        ->toThrow(QueryException::class, 'status columns may only be written by the transition service');
});

it('refuses a status write through Eloquent too', function () {
    $order = Order::factory()->create();
    $order->forceFill(['order_status' => 'CONFIRMED']);

    expect(fn () => $order->save())->toThrow(QueryException::class, 'transition service');
});

it('still allows updates that do not change a status column', function () {
    $order = Order::factory()->create();
    $shipment = Shipment::factory()->create();

    DB::table('orders')->where('id', $order->id)->update(['internal_note' => 'call first', 'order_status' => $order->getRawOriginal('order_status')]);
    DB::table('shipments')->where('id', $shipment->id)->update(['tracking_url' => 'https://example.test/t']);

    expect(DB::table('orders')->where('id', $order->id)->value('internal_note'))->toBe('call first');
});

it('allows the write while the transition context is set, and refuses it again once cleared', function () {
    $order = Order::factory()->create();
    $shipment = Shipment::factory()->create();

    withTransitionContext(function () use ($order, $shipment) {
        DB::table('orders')->where('id', $order->id)->update(['order_status' => 'CONFIRMED']);
        DB::table('shipments')->where('id', $shipment->id)->update(['shipment_status' => 'CREATING']);
    });

    expect(DB::table('orders')->where('id', $order->id)->value('order_status'))->toBe('CONFIRMED')
        ->and((int) DB::table('shipments')->where('id', $shipment->id)->value('status_sequence'))->toBe(1)
        ->and(fn () => DB::table('orders')->where('id', $order->id)->update(['order_status' => 'PROCESSING']))
        ->toThrow(QueryException::class, 'transition service');
});

it('does not guard inserts: a new order starts with its initial statuses', function () {
    $order = Order::factory()->cod()->create();

    expect($order->fresh()->order_status->value)->toBe('COD_VERIFICATION_PENDING');
});
