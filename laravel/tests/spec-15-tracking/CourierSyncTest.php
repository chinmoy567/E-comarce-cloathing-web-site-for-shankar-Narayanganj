<?php

use App\Enums\OrderStatus as O;
use App\Enums\PaymentMethod as M;
use App\Enums\PaymentStatus as P;
use App\Enums\ShipmentStatus as S;
use App\Enums\SyncSkipReason;
use App\Enums\SyncSource;
use App\Models\Courier;
use App\Models\CourierWebhookDelivery;
use App\Models\ShipmentSyncEvent;
use App\Services\Courier\CourierCallException;
use App\Services\Courier\CourierStatusSync;
use App\Services\Courier\Data\CourierStatusUpdate;
use App\Services\Courier\Data\NormalizedTracking;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\CourierHelpers;
use Tests\Support\OrderStateHelpers;

/*
| Spec 15 courier status synchronization (port of the legacy spec-15-tracking courierSync.api and steadfastWebhook.api
| suites): the one idempotent applier behind webhooks and polling, over the real state machine and database.
*/

uses(RefreshDatabase::class, OrderStateHelpers::class, CourierHelpers::class);

const STEADFAST_TOKEN = 'TEST-ONLY-WEBHOOK-TOKEN-3c7d';

beforeEach(function () {
    $this->fakeCouriers();
    config(['services.steadfast.webhook_token' => STEADFAST_TOKEN]);
    // The seeded STEADFAST row exists from the reference seeds; the adapter is the real one.
    Courier::query()->where('code', 'STEADFAST')->update(['is_enabled' => true]);
});

function syncUpdate(object $order, S $status, ?string $eventId = null, SyncSource $source = SyncSource::WEBHOOK, string $courier = 'FAKECO', string $cid = 'CN-LIVE-1'): CourierStatusUpdate
{
    return new CourierStatusUpdate($courier, $cid, $status, $source, $eventId);
}

function shipmentHistory(object $test, object $order): array
{
    return DB::table('order_status_history')->where('order_id', $order->id)->where('status_field', 'shipment_status')
        ->orderBy('created_at')->orderBy('id')->pluck('new_status')->all();
}

describe('idempotent applier (acceptance 2 to 7, tests 1 to 3, 5, 6)', function () {
    it('applies SHIPPED to IN_TRANSIT once and writes one history row', function () {
        $order = $this->parcelOrder(S::SHIPPED);

        $outcome = app(CourierStatusSync::class)->apply(syncUpdate($order, S::IN_TRANSIT, 'evt-1'));

        expect($outcome->applied)->toBeTrue()->and($outcome->status)->toBe(S::IN_TRANSIT)
            ->and($this->statuses($order)['shipment'])->toBe('IN_TRANSIT')
            ->and(shipmentHistory($this, $order))->toBe(['IN_TRANSIT']);
        expect(ShipmentSyncEvent::query()->where('applied', true)->count())->toBe(1);
    });

    it('records a replay as DUPLICATE and writes no second history row (§4.6)', function () {
        $order = $this->parcelOrder(S::SHIPPED);
        $sync = app(CourierStatusSync::class);
        $sync->apply(syncUpdate($order, S::IN_TRANSIT, 'evt-1'));

        $again = $sync->apply(syncUpdate($order, S::IN_TRANSIT, 'evt-1'));

        expect($again->applied)->toBeFalse()->and($again->skipReason)->toBe(SyncSkipReason::DUPLICATE)
            ->and(shipmentHistory($this, $order))->toBe(['IN_TRANSIT']);
    });

    it('treats an older status after a newer one as STALE and never regresses (§4.6)', function () {
        $order = $this->parcelOrder(S::OUT_FOR_DELIVERY);

        $outcome = app(CourierStatusSync::class)->apply(syncUpdate($order, S::IN_TRANSIT, 'late-1'));

        expect($outcome->skipReason)->toBe(SyncSkipReason::STALE)
            ->and($this->statuses($order)['shipment'])->toBe('OUT_FOR_DELIVERY')
            ->and(shipmentHistory($this, $order))->toBe([]);
    });

    it('applies the skipped steps when a courier jumps ahead, each in history', function () {
        $order = $this->parcelOrder(S::SHIPPED);

        $outcome = app(CourierStatusSync::class)->apply(syncUpdate($order, S::OUT_FOR_DELIVERY, 'jump-1'));

        expect($outcome->applied)->toBeTrue()
            ->and(shipmentHistory($this, $order))->toBe(['IN_TRANSIT', 'OUT_FOR_DELIVERY']);
    });

    it('never takes over the admin hand-over: CREATED to IN_TRANSIT is INVALID_TRANSITION and changes nothing', function () {
        $order = $this->parcelOrder(S::CREATED);

        $outcome = app(CourierStatusSync::class)->apply(syncUpdate($order, S::IN_TRANSIT, 'early-1'));

        expect($outcome->skipReason)->toBe(SyncSkipReason::INVALID_TRANSITION)
            ->and($this->statuses($order)['shipment'])->toBe('CREATED')
            ->and(shipmentHistory($this, $order))->toBe([]);
    });

    it('a webhook and a poll reporting the same transition apply it once (acceptance 5)', function () {
        $order = $this->parcelOrder(S::SHIPPED);
        $sync = app(CourierStatusSync::class);

        $first = $sync->apply(syncUpdate($order, S::IN_TRANSIT, 'wh-1'));
        $second = $sync->apply(syncUpdate($order, S::IN_TRANSIT, null, SyncSource::POLL));

        expect($first->applied)->toBeTrue()->and($second->skipReason)->toBe(SyncSkipReason::DUPLICATE)
            ->and(shipmentHistory($this, $order))->toBe(['IN_TRANSIT']);
    });

    it('a sync-driven DELIVERED moves the order atomically and leaves a COD payment PENDING_COLLECTION (§5.21.3, §5.21.4)', function () {
        $order = $this->parcelOrder(S::OUT_FOR_DELIVERY);

        app(CourierStatusSync::class)->apply(syncUpdate($order, S::DELIVERED, 'del-1'));

        expect($this->statuses($order))->toBe(['order' => 'DELIVERED', 'payment' => 'PENDING_COLLECTION', 'shipment' => 'DELIVERED']);
    });

    it('a sync-driven RETURNED moves the order and restores stock (§5.21.6)', function () {
        [$order, $variant] = $this->makeOrder(M::COD, O::PROCESSING, P::PENDING_COLLECTION, S::DELIVERY_FAILED, 2, 10);
        $this->forceShipment($order, S::DELIVERY_FAILED, ['courier' => 'FAKECO', 'courier_order_id' => 'CN-LIVE-1']);
        // Stock is restored only for an order that was once CONFIRMED (the stock was taken at that point).
        App\Models\OrderStatusHistory::factory()->create(['order_id' => $order->id, 'status_field' => App\Enums\StatusField::ORDER_STATUS, 'previous_status' => 'PENDING_CONFIRMATION', 'new_status' => 'CONFIRMED']);

        $outcome = app(CourierStatusSync::class)->apply(syncUpdate($order, S::RETURNED, 'ret-1'));

        expect($outcome->applied)->toBeTrue()
            ->and($this->statuses($order)['order'])->toBe('RETURNED')
            ->and($this->stock($variant))->toBe(12);
    });

    it('records an unknown shipment and ignores it', function () {
        $order = $this->parcelOrder(S::SHIPPED);

        $outcome = app(CourierStatusSync::class)->apply(new CourierStatusUpdate('FAKECO', 'NOPE-1', S::DELIVERED, SyncSource::WEBHOOK, 'x-1'));

        expect($outcome->skipReason)->toBe(SyncSkipReason::UNKNOWN_SHIPMENT)
            ->and(ShipmentSyncEvent::query()->whereNull('shipment_id')->count())->toBe(1);
    });

    it('flags a report that needs a person and leaves the status alone', function () {
        $order = $this->parcelOrder(S::OUT_FOR_DELIVERY);

        $outcome = app(CourierStatusSync::class)->apply(new CourierStatusUpdate('FAKECO', 'CN-LIVE-1', null, SyncSource::WEBHOOK, 'p-1', null, 'Partial delivery: check the panel.'));

        expect($outcome->skipReason)->toBe(SyncSkipReason::UNRECOGNIZED_STATUS)
            ->and($this->shipmentRow($order)->sync_problem)->toContain('Partial delivery')
            ->and($this->statuses($order)['shipment'])->toBe('OUT_FOR_DELIVERY');
    });
});

describe('Steadfast webhook (acceptance 1 to 3, test 4)', function () {
    function steadfastParcel(object $test, S $status = S::OUT_FOR_DELIVERY, string $cid = '9000001'): object
    {
        return (function () use ($status, $cid) {
            [$order] = $this->makeOrder(M::COD, O::PROCESSING, P::PENDING_COLLECTION, $status);
            $this->forceShipment($order, $status, ['courier' => 'STEADFAST', 'courier_order_id' => $cid]);

            return $order;
        })->call($test);
    }

    function postSteadfast(object $test, array $payload, array $opt = []): Illuminate\Testing\TestResponse
    {
        $body = json_encode($payload);
        $headers = [
            'Authorization' => 'Bearer '.($opt['token'] ?? STEADFAST_TOKEN),
            'X-Signature' => hash_hmac('sha256', $body, $opt['signWith'] ?? STEADFAST_TOKEN),
            'Content-Type' => 'application/json',
        ];
        if (isset($opt['idem'])) {
            $headers['Idempotency-Key'] = $opt['idem'];
        }
        foreach ($opt['drop'] ?? [] as $h) {
            unset($headers[$h]);
        }

        $server = collect($headers)->mapWithKeys(fn ($v, $k) => ['HTTP_'.strtoupper(str_replace('-', '_', $k)) => $v])->all() + ['CONTENT_TYPE' => 'application/json'];

        return $test->call('POST', '/api/webhooks/courier/steadfast', [], [], [], $server, $body);
    }

    function deliveryEvent(string $cid, string $status, string $at = '2026-11-06 12:45:30'): array
    {
        return ['notification_type' => 'delivery_status', 'consignment_id' => (int) $cid, 'invoice' => 'X', 'cod_amount' => 500, 'status' => $status, 'delivery_charge' => 60, 'tracking_message' => 'm', 'updated_at' => $at];
    }

    it('a signed delivered event delivers the shipment and cascades the order', function () {
        $order = steadfastParcel($this);

        postSteadfast($this, deliveryEvent('9000001', 'delivered'), ['idem' => 'evt-delivered-1'])->assertOk()->assertJsonPath('data.received', true);

        expect($this->statuses($order))->toBe(['order' => 'DELIVERED', 'payment' => 'PENDING_COLLECTION', 'shipment' => 'DELIVERED']);
        expect(CourierWebhookDelivery::query()->where('signature_valid', true)->where('http_status_returned', 200)->count())->toBe(1);
    });

    it('a wrong signature, a wrong Bearer token or a missing signature is 401, records signature_valid false and changes nothing', function () {
        $order = steadfastParcel($this);
        $event = deliveryEvent('9000001', 'delivered');

        postSteadfast($this, $event, ['signWith' => 'not-the-token'])->assertStatus(401)->assertJsonPath('error.code', 'UNAUTHORIZED');
        postSteadfast($this, $event, ['token' => 'not-the-token'])->assertStatus(401);
        postSteadfast($this, $event, ['drop' => ['X-Signature']])->assertStatus(401);

        expect($this->statuses($order)['shipment'])->toBe('OUT_FOR_DELIVERY')
            ->and(CourierWebhookDelivery::query()->where('signature_valid', false)->where('http_status_returned', 401)->count())->toBe(3)
            ->and(ShipmentSyncEvent::query()->count())->toBe(0);
    });

    it('stores a digest of the delivery, never the body', function () {
        steadfastParcel($this);
        postSteadfast($this, deliveryEvent('9000001', 'delivered'), ['idem' => 'd-1'])->assertOk();

        $row = DB::table('courier_webhook_deliveries')->first();
        expect($row->payload_digest)->toMatch('/^[0-9a-f]{64}$/')->and(json_encode($row))->not->toContain('delivery_status');
    });

    it('a retried event with the same Idempotency-Key is 200 and applied once (acceptance 3)', function () {
        $order = steadfastParcel($this, S::IN_TRANSIT);

        postSteadfast($this, deliveryEvent('9000001', 'cancelled'), ['idem' => 'evt-retry-1'])->assertOk();
        postSteadfast($this, deliveryEvent('9000001', 'cancelled'), ['idem' => 'evt-retry-1'])->assertOk();

        expect($this->statuses($order)['shipment'])->toBe('DELIVERY_FAILED')
            ->and(array_count_values(shipmentHistory($this, $order))['DELIVERY_FAILED'])->toBe(1)
            ->and(ShipmentSyncEvent::query()->where('skip_reason', 'DUPLICATE')->count())->toBe(1);
    });

    it('a partial delivery leaves the status alone and flags the shipment', function () {
        $order = steadfastParcel($this);

        postSteadfast($this, deliveryEvent('9000001', 'partial_delivered'), ['idem' => 'evt-partial-1'])->assertOk();

        expect($this->statuses($order)['shipment'])->toBe('OUT_FOR_DELIVERY')
            ->and($this->shipmentRow($order)->sync_problem)->toContain('partial delivery')
            ->and($this->statuses($order)['order'])->toBe('PROCESSING');
    });

    it('non-status events, unknown consignments, unknown couriers and a courier without a webhook are acknowledged and ignored', function () {
        $order = steadfastParcel($this, S::IN_TRANSIT);

        postSteadfast($this, ['notification_type' => 'tracking_update', 'consignment_id' => 9000001, 'text' => 'At hub'])->assertOk();
        postSteadfast($this, deliveryEvent('123', 'delivered'), ['idem' => 'evt-unknown-1'])->assertOk();
        $this->postJson('/api/webhooks/courier/NOSUCH', ['x' => 1])->assertOk();
        $this->postJson('/api/webhooks/courier/pathao', ['x' => 1])->assertOk();

        expect($this->statuses($order)['shipment'])->toBe('IN_TRANSIT');
    });

    it('an unparseable but correctly signed body is 400', function () {
        steadfastParcel($this);
        $body = '[1,2]';
        $this->call('POST', '/api/webhooks/courier/steadfast', [], [], [], [
            'HTTP_AUTHORIZATION' => 'Bearer '.STEADFAST_TOKEN, 'HTTP_X_SIGNATURE' => hash_hmac('sha256', $body, STEADFAST_TOKEN), 'CONTENT_TYPE' => 'application/json',
        ], $body)->assertStatus(400);
    });

    it('with no token configured every delivery is refused', function () {
        config(['services.steadfast.webhook_token' => '']);
        steadfastParcel($this);

        postSteadfast($this, deliveryEvent('9000001', 'delivered'), ['token' => '', 'signWith' => ''])->assertStatus(401);
    });
});

describe('polling and the cached refresh (acceptance 24, test 18)', function () {
    it('courier:poll applies a changed status from the courier', function () {
        $order = $this->parcelOrder(S::SHIPPED);
        $this->fake->details = new NormalizedTracking(S::IN_TRANSIT, [['status' => S::IN_TRANSIT, 'occurred_at' => '2026-11-06T08:00:00.000Z', 'description' => 'At hub']]);

        $this->artisan('courier:poll')->assertSuccessful();

        expect($this->statuses($order)['shipment'])->toBe('IN_TRANSIT')
            ->and(json_decode($this->shipmentRow($order)->last_events, true)[0]['description'])->toBe('At hub');
    });

    it('asks the courier at most once per TTL however often it is refreshed', function () {
        $order = $this->parcelOrder(S::SHIPPED);
        $sync = app(CourierStatusSync::class);
        $shipment = fn () => App\Models\Shipment::query()->where('order_id', $order->id)->first();

        $first = $sync->refresh($shipment());
        $second = $sync->refresh($shipment());

        expect($first['called'])->toBeTrue()->and($second['called'])->toBeFalse()
            ->and($this->courierCalls($order, 'TRACK'))->toBe(1);
    });

    it('a provider failure never changes the shipment and a transient one raises no sync problem', function () {
        $order = $this->parcelOrder(S::SHIPPED);
        $this->fake->detailsFail = new CourierCallException('Timed out.', 504);

        $this->artisan('courier:poll')->assertSuccessful();

        expect($this->statuses($order)['shipment'])->toBe('SHIPPED')->and($this->shipmentRow($order)->sync_problem)->toBeNull();
    });

    it('an unrecognized or rejected provider answer flags the shipment for a person', function () {
        $order = $this->parcelOrder(S::SHIPPED);
        $this->fake->detailsFail = new CourierCallException('Credentials rejected.', 401);

        $this->artisan('courier:poll')->assertSuccessful();

        expect($this->shipmentRow($order)->sync_problem)->toBe('Credentials rejected.');
    });

    it('skips parcels that are done, not yet at the courier, or on a courier without tracking', function () {
        $delivered = $this->parcelOrder(S::DELIVERED);
        $created = $this->shippableOrder(M::COD);
        $paused = $this->parcelOrder(S::SHIPPED, 'FAKE2');
        Courier::query()->where('code', 'FAKE2')->update(['supports_tracking' => false]);

        $this->artisan('courier:poll')->expectsOutputToContain('Examined 0 parcel(s)')->assertSuccessful();
    });
});
