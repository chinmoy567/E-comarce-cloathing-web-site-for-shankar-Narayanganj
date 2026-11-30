<?php

use App\Enums\OrderStatus as O;
use App\Enums\PaymentMethod as M;
use App\Enums\PaymentStatus as P;
use App\Enums\ShipmentStatus as S;
use App\Models\Courier;
use App\Services\Courier\CourierStatusSync;
use App\Services\Courier\Data\NormalizedTracking;
use App\Services\Courier\TrackOrderService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\CourierHelpers;
use Tests\Support\OrderStateHelpers;

/*
| Spec 15 public Track Order (port of the legacy trackOrder.api suite; 04-courier §4.14 and §4.16): the courier id
| lookup, its non-enumeration, its payload hygiene, and the honest "not available yet" answer. The pages are
| server-rendered, so these run through the real routes, Form Request, limiter, view and database.
*/

uses(RefreshDatabase::class, OrderStateHelpers::class, CourierHelpers::class);

beforeEach(function () {
    $this->fakeCouriers();
    // A long TTL, so a lookup serves the stored snapshot instead of calling the (fake) courier.
    config(['frabrilike.courier.track_refresh_ttl_seconds' => 3600]);
});

function trackJson(object $test, string $id): array
{
    $service = app(TrackOrderService::class);

    return $service->lookup($id);
}

/** A parcel the courier already reported on, so the snapshot is served and no courier call happens. */
function trackedParcel(object $test, S $status = S::IN_TRANSIT, array $shipment = []): object
{
    $order = (fn () => $this->parcelOrder($status))->call($test);
    DB::table('shipments')->where('order_id', $order->id)->update($shipment + [
        'last_synced_at' => now()->utc()->format('Y-m-d H:i:s.u'),
        'last_events' => json_encode([
            ['status' => 'CREATED', 'occurred_at' => '2026-11-05T04:00:00.000Z', 'description' => 'Parcel created'],
            ['status' => $status->value, 'occurred_at' => '2026-11-06T06:00:00.000Z', 'description' => 'At the hub'],
        ]),
        'last_delivery_area' => null,
    ]);

    return $order;
}

describe('the lookup (acceptance 8 to 10, tests 7 to 9, 19)', function () {
    it('shows the courier, the shipment status, the events and the courier link for a valid id (acceptance 8)', function () {
        Courier::query()->where('code', 'FAKECO')->update(['tracking_url_template' => 'https://track.example.com/{trackingId}']);
        trackedParcel($this);

        $res = $this->post('/track-order', ['tracking_id' => 'CN-LIVE-1'])->assertOk();

        $res->assertSee('CN-LIVE-1')->assertSee('Fake Express')->assertSee('In Transit')
            ->assertSee('https://track.example.com/CN-LIVE-1', false)->assertSee('rel="noopener noreferrer"', false)
            ->assertSee('Delivering to Gulshan, Dhaka');
        expect($res->headers->get('Cache-Control'))->toContain('no-store');
    });

    it('keeps the payload to exactly the customer-safe key set and no order-status value (§4.14.6, §4.16)', function () {
        trackedParcel($this);

        $result = trackJson($this, 'CN-LIVE-1');

        // A key-set assertion: a future field addition fails here instead of leaking.
        expect(array_keys($result))->toBe(['found', 'trackingId', 'courierName', 'shipmentStatus', 'events', 'estimatedDeliveryAt', 'deliveryAreaSummary', 'courierTrackingUrl']);
        $text = json_encode($result);
        foreach (['order_status', 'orderStatus', 'orderNumber', 'payment', 'internal_note', 'risk', 'phone', 'detailed_address', 'customer_id', 'bkash'] as $leak) {
            expect($text)->not->toContain($leak);
        }
        expect($result['shipmentStatus'])->toBe(S::IN_TRANSIT);
    });

    it('never renders an order status, order number, phone or full address on the page', function () {
        $order = trackedParcel($this, S::IN_TRANSIT, []);

        $this->post('/track-order', ['tracking_id' => 'CN-LIVE-1'])->assertOk()
            ->assertDontSee($order->order_number)->assertDontSee($order->phone_number)->assertDontSee('House 1, Road 2')
            ->assertDontSee('Processing')->assertDontSee('Pending Collection');
    });

    it('answers an unknown id, an id before the courier has the parcel, and a shared id with the same generic body (acceptance 9)', function () {
        $notShipped = $this->shippableOrder(M::COD);
        DB::table('shipments')->where('order_id', $notShipped->id)->update(['courier' => 'FAKECO', 'courier_order_id' => 'CN-NOTYET']);
        // The same string at two couriers: ambiguous, so silent.
        $a = $this->parcelOrder(S::SHIPPED, 'FAKECO');
        DB::table('shipments')->where('order_id', $a->id)->update(['courier_order_id' => 'DUP-1']);
        $b = $this->parcelOrder(S::SHIPPED, 'FAKE2');
        DB::table('shipments')->where('order_id', $b->id)->update(['courier_order_id' => 'DUP-1']);

        $bodies = collect(['NOPE-12345', 'CN-NOTYET', 'DUP-1'])->map(fn ($id) => trackJson($this, $id));

        expect($bodies->pluck('reason')->unique()->all())->toBe(['GENERIC'])
            ->and($bodies->pluck('message')->unique()->all())->toBe([TrackOrderService::GENERIC]);
        // And over HTTP the pages are byte-identical apart from the CSRF token.
        $strip = fn ($r) => preg_replace(['/name="_token" value="[^"]+"/', '/nonce="[^"]+"/'], '', $r->getContent());
        $first = $strip($this->post('/track-order', ['tracking_id' => 'NOPE-12345'])->assertOk());
        $second = $strip($this->post('/track-order', ['tracking_id' => 'CN-NOTYET'])->assertOk());
        expect($first)->toBe($second)->and($first)->toContain(TrackOrderService::GENERIC);
    });

    it('says "not available yet" only for a real store Order Number with no parcel, and fabricates nothing (acceptance 10, test 9)', function () {
        $order = $this->shippableOrder(M::COD);

        $found = trackJson($this, $order->order_number);
        $unknown = trackJson($this, 'ZZ9999');

        expect($found['found'])->toBeFalse()->and($found['reason'])->toBe('NOT_AVAILABLE_YET')->and($found['message'])->toBe(TrackOrderService::NOT_AVAILABLE_YET)
            ->and($unknown['reason'])->toBe('GENERIC');
        $this->post('/track-order', ['tracking_id' => $order->order_number])->assertOk()
            ->assertSee(TrackOrderService::NOT_AVAILABLE_YET)->assertSee('data-lookup-link', false);
        // No tracking id was generated for the order.
        expect($this->shipmentRow($order)->courier_order_id)->toBeNull();
    });

    it('offers the guest-lookup link only for NOT_AVAILABLE_YET, never for the generic miss', function () {
        $this->post('/track-order', ['tracking_id' => 'NOPE-12345'])->assertOk()->assertSee('data-reason="GENERIC"', false)->assertDontSee('data-lookup-link', false);
    });

    it('rejects malformed input before any lookup, with a plain message (§4.16)', function () {
        foreach (['abc', str_repeat('A', 65), 'has space', "x'; DROP--", 'ü-ünicode'] as $bad) {
            $this->from('/track-order')->post('/track-order', ['tracking_id' => $bad])
                ->assertRedirect('/track-order')->assertSessionHasErrors('tracking_id');
        }
        $this->get('/track-order')->assertOk()->assertSee('Order ID / Tracking ID');
    });

    it('is public: no login, no redirect, and the form carries the exact helper text (§4.14.3)', function () {
        $this->get('/track-order')->assertOk()
            ->assertSee('Track Your Order')
            ->assertSee('You can find your Order ID or Tracking ID in the SMS sent by the courier, or on your order confirmation once the shipment has been created.')
            ->assertSee('noindex, nofollow', false);
    });

    it('serves the stored events and shows only what the courier reported, with the trail current at the status', function () {
        trackedParcel($this, S::OUT_FOR_DELIVERY);

        $page = $this->post('/track-order', ['tracking_id' => 'CN-LIVE-1'])->assertOk();

        $page->assertSee('At the hub')->assertSee('aria-current="step"', false)->assertSee('Current');
        // A node with no event and no later state shows no invented time.
        expect(substr_count($page->getContent(), '<time '))->toBe(2);
    });

    it('shows a returned parcel as an exception node and does not invent the later steps', function () {
        trackedParcel($this, S::DELIVERY_FAILED);

        $this->post('/track-order', ['tracking_id' => 'CN-LIVE-1'])->assertOk()->assertSee('Delivery Failed')->assertDontSee('Delivered<', false);
    });
});

describe('the cached courier refresh (acceptance 24, test 18)', function () {
    it('two lookups inside the TTL make at most one courier call', function () {
        $order = $this->parcelOrder(S::SHIPPED);
        $this->fake->details = new NormalizedTracking(S::SHIPPED, [['status' => S::SHIPPED, 'occurred_at' => null, 'description' => 'Picked up']]);
        config(['frabrilike.courier.track_refresh_ttl_seconds' => 300]);

        $this->post('/track-order', ['tracking_id' => 'CN-LIVE-1'])->assertOk()->assertSee('Picked up');
        $this->post('/track-order', ['tracking_id' => 'CN-LIVE-1'])->assertOk();

        expect($this->courierCalls($order, 'TRACK'))->toBe(1);
    });

    it('a lookup that finds a newer courier status applies it through the one applier', function () {
        $order = $this->parcelOrder(S::SHIPPED);
        $this->fake->details = new NormalizedTracking(S::IN_TRANSIT, [['status' => S::IN_TRANSIT, 'occurred_at' => null, 'description' => 'Moving']]);
        config(['frabrilike.courier.track_refresh_ttl_seconds' => 300]);

        $this->post('/track-order', ['tracking_id' => 'CN-LIVE-1'])->assertOk()->assertSee('In Transit');

        expect($this->statuses($order)['shipment'])->toBe('IN_TRANSIT');
    });

    it('a failing courier never breaks the page: the stored status is shown', function () {
        $this->parcelOrder(S::SHIPPED);
        $this->fake->detailsFail = new App\Services\Courier\CourierCallException('Timed out.', 504);
        config(['frabrilike.courier.track_refresh_ttl_seconds' => 300]);

        $this->post('/track-order', ['tracking_id' => 'CN-LIVE-1'])->assertOk()->assertSee('Shipped');
    });
});

describe('the limiter (acceptance 15, 16, test 13)', function () {
    beforeEach(function () {
        config(['frabrilike.rate_limits.track-order.max' => 3, 'frabrilike.rate_limits.track-order.ip_max' => 50,
            'frabrilike.rate_limits.guest-order-lookup.max' => 3, 'frabrilike.rate_limits.guest-order-lookup.ip_max' => 50]);
        Illuminate\Support\Facades\Cache::flush();
    });

    it('allows requests under the limit and returns 429 with Retry-After and a non-revealing message over it', function () {
        foreach (range(1, 3) as $i) {
            $this->post('/track-order', ['tracking_id' => 'NOPE-12345'])->assertOk();
        }

        $this->post('/track-order', ['tracking_id' => 'NOPE-12345'])->assertStatus(429)->assertHeader('Retry-After')
            ->assertSee('Too many attempts')->assertDontSee('could not be found');
    });

    it('exhausting Track Order leaves the guest lookup usable, and the reverse', function () {
        foreach (range(1, 4) as $i) {
            $this->post('/track-order', ['tracking_id' => 'NOPE-12345']);
        }
        $this->post('/orders/lookup', ['order_number' => 'AB1234', 'phone_number' => '01712345678'])->assertOk();

        foreach (range(1, 4) as $i) {
            $this->post('/orders/lookup', ['order_number' => 'ZZ0001', 'phone_number' => '01712345678']);
        }
        $this->post('/track-order', ['tracking_id' => 'OTHER-12345'])->assertOk();
    });
});
