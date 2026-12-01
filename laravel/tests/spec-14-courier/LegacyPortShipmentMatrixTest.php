<?php

use App\Enums\OrderStatus as O;
use App\Enums\PaymentMethod as M;
use App\Enums\PaymentStatus as P;
use App\Enums\ShipmentStatus as S;
use App\Models\User;
use App\Services\Courier\CourierCallException;
use App\Services\Courier\CourierRegistry;
use App\Services\Courier\Data\CancelResult;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\CourierHelpers;
use Tests\Support\OrderStateHelpers;
use Tests\Support\StaffHelpers;

/*
| Spec 14, step 24 port of the legacy courierShipment.api matrices that had no Pest twin: one named test per shipment
| state for create / retry / change-courier / mark-shipped, the bKash and COD readiness table (04-courier 4.3, 4.4,
| 07 5.21.4, 5.21.5, 5.21.9), and the courier-cancel paths for SHIPPED and IN_TRANSIT parcels (07 5.21.7).
| Real routes, state machine and MySQL; the courier is the scriptable fake, so nothing leaves the machine.
*/

uses(RefreshDatabase::class, StaffHelpers::class, OrderStateHelpers::class, CourierHelpers::class);

beforeEach(function () {
    $this->admin = User::factory()->admin()->create(['must_change_password' => false]);
    $this->asStaff($this->admin);
    $this->fakeCouriers();
});

/** An order whose shipment sits in $status, with a parcel id where one would exist. */
function orderInShipmentState($test, S $status)
{
    return (function () use ($status) {
        $order = $this->parcelOrder($status);
        if ($status === S::CREATING) {
            $this->forceShipment($order, S::CREATING, ['creating_started_at' => now()->format('Y-m-d H:i:s.u'), 'courier_order_id' => null]);
        }
        if (in_array($status, [S::NOT_CREATED, S::CREATION_FAILED], true)) {
            $this->forceShipment($order, $status, ['courier_order_id' => null, 'courier' => $status === S::CREATION_FAILED ? 'FAKECO' : null]);
        }

        return $order;
    })->call($test);
}

/** Dataset rows named by shipment state. @return array<string, array{0: S}> */
function states(S ...$states): array
{
    return collect($states)->mapWithKeys(fn (S $s) => [$s->value => [$s]])->all();
}

describe('create when a parcel already exists (spec 14 test 2, acceptance 7)', function () {
    it('answers SHIPMENT_ALREADY_EXISTS from %s with no courier call and the shipment untouched', function (S $status) {
        $order = orderInShipmentState($this, $status);
        $before = $this->shipmentRow($order);
        $history = $this->historyCount($order);

        $this->postJson($this->shipUrl($order), ['courierCode' => 'FAKECO'])->assertStatus(409)->assertJsonPath('error.code', 'SHIPMENT_ALREADY_EXISTS');

        $after = $this->shipmentRow($order);
        expect($this->fake->created)->toBe([])
            ->and($after->shipment_status)->toBe($status->value)
            ->and($after->courier_order_id)->toBe($before->courier_order_id)
            ->and($this->historyCount($order))->toBe($history);
    })->with(states(S::CREATED, S::SHIPPED, S::IN_TRANSIT, S::OUT_FOR_DELIVERY, S::DELIVERED, S::DELIVERY_FAILED, S::RETURNED));
});

describe('retry (spec 14 test 5, acceptance 10)', function () {
    it('answers INVALID_TRANSITION when the order has no shipment row yet', function () {
        $order = $this->shippableOrder(M::COD);
        DB::table('shipments')->where('order_id', $order->id)->delete();

        $this->postJson($this->shipUrl($order, '/retry'))->assertStatus(409)->assertJsonPath('error.code', 'INVALID_TRANSITION');

        expect($this->fake->created)->toBe([]);
    });

    it('answers INVALID_TRANSITION from %s with no courier call and the state unchanged', function (S $status) {
        $order = orderInShipmentState($this, $status);

        $this->postJson($this->shipUrl($order, '/retry'))->assertStatus(409)->assertJsonPath('error.code', 'INVALID_TRANSITION');

        expect($this->fake->created)->toBe([])->and($this->statuses($order)['shipment'])->toBe($status->value);
    })->with(states(S::NOT_CREATED, S::CREATED, S::SHIPPED, S::IN_TRANSIT, S::OUT_FOR_DELIVERY, S::DELIVERED, S::DELIVERY_FAILED, S::RETURNED));
});

describe('change courier (spec 14 test 6, acceptance 11)', function () {
    it('answers INVALID_TRANSITION from %s with no courier call and the state unchanged', function (S $status) {
        $order = orderInShipmentState($this, $status);

        $this->postJson($this->shipUrl($order, '/change-courier'), ['courierCode' => 'FAKE2'])->assertStatus(409)->assertJsonPath('error.code', 'INVALID_TRANSITION');

        expect($this->fake->created)->toBe([])->and($this->statuses($order)['shipment'])->toBe($status->value);
    })->with(states(S::NOT_CREATED, S::CREATED, S::SHIPPED, S::DELIVERED));

    it('creates once through the new courier and leaves the failed attempt as the only call on the old one', function () {
        $order = $this->shippableOrder(M::COD);
        $this->fake->onCreate = fn () => throw new CourierCallException('Rejected.', 422);
        $this->postJson($this->shipUrl($order), ['courierCode' => 'FAKECO'])->assertStatus(502);
        $this->fake->onCreate = null;

        $this->postJson($this->shipUrl($order, '/change-courier'), ['courierCode' => 'FAKE2'])->assertOk()
            ->assertJsonPath('data.status', 'CREATED')->assertJsonPath('data.courierName', 'Second Fake')->assertJsonPath('data.lastError', null);

        expect($this->fake->created)->toHaveCount(1)
            ->and(app(CourierRegistry::class)->get('fake2')->created)->toHaveCount(1);
    });
});

describe('mark as shipped (07 5.21.9, spec 14 test 7, acceptance 12)', function () {
    it('answers INVALID_TRANSITION from %s and writes nothing', function (S $status) {
        $order = orderInShipmentState($this, $status);
        $history = $this->historyCount($order);

        $this->postJson($this->shipUrl($order, '/mark-shipped'))->assertStatus(409)->assertJsonPath('error.code', 'INVALID_TRANSITION');

        $row = $this->shipmentRow($order);
        expect($row->shipment_status)->toBe($status->value)->and($row->shipped_at)->toBeNull()->and($this->historyCount($order))->toBe($history);
    })->with(states(S::NOT_CREATED, S::CREATING, S::CREATION_FAILED, S::SHIPPED, S::DELIVERED));

    it('moves CREATED to SHIPPED and leaves the order and payment statuses alone, with one audit row for the actor', function () {
        $order = $this->shippableOrder(M::COD);
        $this->postJson($this->shipUrl($order), ['courierCode' => 'FAKECO'])->assertOk();
        $before = $this->statuses($order);

        $this->postJson($this->shipUrl($order, '/mark-shipped'))->assertOk()->assertJsonPath('data.status', 'SHIPPED');

        $after = $this->statuses($order);
        expect([$after['order'], $after['payment']])->toBe([$before['order'], $before['payment']])->and($after['shipment'])->toBe('SHIPPED');
        $history = DB::table('order_status_history')->where('order_id', $order->id)->where('new_status', 'SHIPPED')->first();
        expect($history->previous_status)->toBe('CREATED')->and($history->actor_user_id)->toBe($this->admin->id);
        expect(DB::table('audit_logs')->where('actor_user_id', $this->admin->id)->where('action', 'shipment_status_change')->count())->toBeGreaterThanOrEqual(1);
    });
});

describe('who may ship and when (04-courier 4.3, 4.4; spec 14 test 8, acceptance 3)', function () {
    it('refuses a :dataset order with the stated error, no courier call and no shipment history', function (M $method, O $order, P $payment, string $code) {
        [$record] = $this->makeOrder($method, $order, $payment);
        $history = $this->historyCount($record);

        $this->postJson($this->shipUrl($record), ['courierCode' => 'FAKECO'])->assertStatus(409)->assertJsonPath('error.code', $code);

        expect($this->fake->created)->toBe([])->and($this->statuses($record)['shipment'])->toBe('NOT_CREATED')->and($this->historyCount($record))->toBe($history);
    })->with([
        'bKash CONFIRMED / PENDING_VERIFICATION' => [M::BKASH, O::CONFIRMED, P::PENDING_VERIFICATION, 'PAYMENT_NOT_VERIFIED'],
        'bKash CONFIRMED / REJECTED' => [M::BKASH, O::CONFIRMED, P::REJECTED, 'PAYMENT_NOT_VERIFIED'],
        'bKash PROCESSING / PENDING_VERIFICATION' => [M::BKASH, O::PROCESSING, P::PENDING_VERIFICATION, 'PAYMENT_NOT_VERIFIED'],
        'bKash PENDING_CONFIRMATION / PENDING_VERIFICATION' => [M::BKASH, O::PENDING_CONFIRMATION, P::PENDING_VERIFICATION, 'ORDER_NOT_READY_FOR_SHIPMENT'],
        'bKash PENDING_CONFIRMATION / PAID_VERIFIED' => [M::BKASH, O::PENDING_CONFIRMATION, P::PAID_VERIFIED, 'ORDER_NOT_READY_FOR_SHIPMENT'],
        'bKash CANCELLED / PAID_VERIFIED' => [M::BKASH, O::CANCELLED, P::PAID_VERIFIED, 'ORDER_NOT_READY_FOR_SHIPMENT'],
        'COD COD_VERIFICATION_PENDING / PENDING_COLLECTION' => [M::COD, O::COD_VERIFICATION_PENDING, P::PENDING_COLLECTION, 'ORDER_NOT_READY_FOR_SHIPMENT'],
        'COD CANCELLED / PENDING_COLLECTION' => [M::COD, O::CANCELLED, P::PENDING_COLLECTION, 'ORDER_NOT_READY_FOR_SHIPMENT'],
        'COD DELIVERED / PAID_COLLECTED' => [M::COD, O::DELIVERED, P::PAID_COLLECTED, 'ORDER_NOT_READY_FOR_SHIPMENT'],
    ]);

    it('lets a :dataset order create a shipment (COD needs no payment verification)', function (M $method, O $order, P $payment) {
        [$record] = $this->makeOrder($method, $order, $payment);

        $this->postJson($this->shipUrl($record), ['courierCode' => 'FAKECO'])->assertOk()->assertJsonPath('data.status', 'CREATED');

        expect($this->fake->created)->toHaveCount(1);
    })->with([
        'bKash CONFIRMED / PAID_VERIFIED' => [M::BKASH, O::CONFIRMED, P::PAID_VERIFIED],
        'bKash PROCESSING / PAID_VERIFIED' => [M::BKASH, O::PROCESSING, P::PAID_VERIFIED],
        'COD CONFIRMED / PENDING_COLLECTION' => [M::COD, O::CONFIRMED, P::PENDING_COLLECTION],
        'COD PROCESSING / PENDING_COLLECTION' => [M::COD, O::PROCESSING, P::PENDING_COLLECTION],
    ]);
});

describe('the courier cancel port for parcels past CREATED (07 5.21.7, spec 14 test 14)', function () {
    it('sends a :dataset parcel through the courier cancel, and a refusal blocks the order cancel', function (S $status) {
        $order = $this->parcelOrder($status);
        $this->fake->cancelResult = new CancelResult(false, 'Parcel already picked up by the rider.');
        $history = $this->historyCount($order);

        $response = $this->postJson('/admin/orders/'.$order->order_number.'/cancel', ['reason' => 'customer asked to cancel'])
            ->assertStatus(409)->assertJsonPath('error.code', 'COURIER_CANCELLATION_FAILED');

        expect($response->json('error.message'))->toContain('Parcel already picked up by the rider.')
            ->and($this->fake->cancelled)->toBe(['CN-LIVE-1'])
            ->and($this->statuses($order)['order'])->toBe('PROCESSING')
            ->and($this->shipmentRow($order)->cancelled_with_courier_at)->toBeNull()
            ->and($this->historyCount($order))->toBe($history);
    })->with(states(S::CREATED, S::SHIPPED, S::IN_TRANSIT));

    it('records a successful CANCEL call row when the courier cancels', function () {
        $order = $this->parcelOrder();

        $this->postJson('/admin/orders/'.$order->order_number.'/cancel', ['reason' => 'customer asked to cancel'])->assertOk();

        expect(DB::table('courier_requests')->where('operation', 'CANCEL')->where('succeeded', true)->count())->toBe(1);
    });

    it('never reaches the courier when the state machine itself rejects the cancellation', function () {
        $order = $this->parcelOrder();
        $this->forceStatuses($order, O::DELIVERED, null);

        $response = $this->postJson('/admin/orders/'.$order->order_number.'/cancel', ['reason' => 'customer asked to cancel'])->assertStatus(409);

        expect($response->json('error.code'))->not->toBe('COURIER_CANCELLATION_FAILED')->and($this->fake->cancelled)->toBe([]);
    });
});
