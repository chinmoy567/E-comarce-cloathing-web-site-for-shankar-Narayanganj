<?php

use App\Enums\OrderStatus as O;
use App\Enums\PaymentMethod as M;
use App\Enums\PaymentStatus as P;
use App\Enums\ShipmentStatus as S;
use App\Models\Customer;
use App\Models\Order;
use App\Models\User;
use App\Services\Orders\CustomerOrderService;
use App\Support\StatusLabels;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\CourierHelpers;
use Tests\Support\OrderStateHelpers;

/*
| Spec 15 guest order lookup and the customer's order history (port of the legacy guestLookupAndHistory suite;
| 02-customer §2.6 and §2.9.5 to §2.9.7, 04-courier §4.14.5, 07-order-state-machine §5.21.11). Real routes, limiters,
| views and database.
*/

uses(RefreshDatabase::class, OrderStateHelpers::class, CourierHelpers::class);

beforeEach(function () {
    $this->fakeCouriers();
    config(['frabrilike.rate_limits.guest-order-lookup.max' => 50, 'frabrilike.rate_limits.guest-order-lookup.ip_max' => 100]);
});

function lookupOrder(object $test, ?object $order = null, array $attributes = []): object
{
    return (function () use ($order, $attributes) {
        $order ??= $this->makeOrder(M::COD, O::PROCESSING, P::PENDING_COLLECTION, S::NOT_CREATED, attributes: $attributes + ['phone_number' => '01712345678'])[0];

        return $order;
    })->call($test);
}

function lookup(object $test, string $number, string $phone)
{
    return $test->post('/orders/lookup', ['order_number' => $number, 'phone_number' => $phone]);
}

describe('guest lookup (acceptance 11 to 14, tests 10 to 12, 14)', function () {
    it('shows the 2.9.6 field set for a matching pair', function () {
        $order = lookupOrder($this, null, ['coupon_code' => 'SAVE10', 'discount_amount' => '100.00', 'subtotal' => '1100.00', 'total_amount' => '1060.00']);

        lookup($this, $order->order_number, '01712345678')->assertOk()
            ->assertSee($order->order_number)->assertSee('Processing')->assertSee('Pending Collection')->assertSee('Not Created')
            ->assertSee('Cash on Delivery')->assertSee('SAVE10')->assertSee('৳ 1,060.00')
            ->assertSee('Delivering to Gulshan, Dhaka')->assertSee('Shipment: Not yet created')
            ->assertHeader('Cache-Control');
    });

    it('matches every phone formatting variant to the same order (acceptance 14, test 14)', function () {
        $order = lookupOrder($this);

        foreach (['01712345678', '+8801712345678', '8801712345678', '017 1234-5678'] as $variant) {
            lookup($this, $order->order_number, $variant)->assertSee('data-order-number', false)->assertDontSee('data-not-found', false);
        }
    });

    it('is case-insensitive on the order number', function () {
        $order = lookupOrder($this);

        lookup($this, strtolower($order->order_number), '01712345678')->assertSee('data-order-number', false);
    });

    it('needs both values: the number alone, the phone alone and a mismatched pair all fail the same way (acceptance 12, tests 10, 11)', function () {
        $order = lookupOrder($this);
        $other = lookupOrder($this, null, ['phone_number' => '01899999999']);

        $strip = fn ($r) => preg_replace(['/name="_token" value="[^"]+"/', '/nonce="[^"]+"/'], '', $r->getContent());
        $pages = [
            'wrong phone' => lookup($this, $order->order_number, '01899999999'),
            'unknown number' => lookup($this, 'ZZ9999', '01712345678'),
            'number only' => $this->post('/orders/lookup', ['order_number' => $order->order_number]),
            'phone only' => $this->post('/orders/lookup', ['phone_number' => '01712345678']),
            'garbage phone' => lookup($this, $order->order_number, 'not-a-phone'),
            'other order, my phone' => lookup($this, $other->order_number, '01712345678'),
        ];

        foreach ($pages as $name => $res) {
            $res->assertOk()->assertSee(CustomerOrderService::NOT_FOUND)->assertDontSee($order->order_number)->assertDontSee('data-order-number', false);
        }
        expect(collect($pages)->map($strip)->unique()->count())->toBe(1);
    });

    it('never puts the pair in a URL: GET is not a lookup and the form posts', function () {
        $order = lookupOrder($this);

        $this->get('/orders/lookup?order_number='.$order->order_number.'&phone_number=01712345678')->assertOk()
            ->assertDontSee('data-order-number', false)->assertDontSee($order->order_number);
        expect(app('router')->getRoutes()->match(Illuminate\Http\Request::create('/orders/lookup', 'POST'))->uri())->toBe('orders/lookup');
    });

    it('keeps the payload to the customer-safe set: no risk result, proof, full Transaction ID, admin note or internal id (acceptance 13, test 12)', function () {
        $order = lookupOrder($this, null, ['internal_note' => 'ADMIN-ONLY-NOTE', 'bkash_transaction_id' => 'TRXSECRET99', 'idempotency_key' => 'IDEMP-SECRET-KEY']);
        DB::table('customer_risk_checks')->insert(['id' => (string) Illuminate\Support\Str::uuid(), 'customer_id' => $order->customer_id, 'phone_number' => '01712345678', 'risk_level' => 'HIGH', 'provider' => 'test', 'risk_score' => 91, 'checked_at' => now()]);

        $view = app(CustomerOrderService::class)->guestLookup($order->order_number, '01712345678');

        expect(array_keys($view))->toBe(['orderNumber', 'placedAt', 'orderStatus', 'paymentStatus', 'shipmentStatus', 'paymentMethod', 'amounts', 'appliedCouponCode', 'items', 'deliveryAddressSummary', 'shipment', 'paymentResubmissionAllowed', 'statusHistory', 'purchaseEventId', 'purchasePixel', 'trackOrder']);
        $page = lookup($this, $order->order_number, '01712345678')->assertOk();
        foreach (['ADMIN-ONLY-NOTE', 'TRXSECRET99', 'IDEMP-SECRET-KEY', 'HIGH', $order->id, $order->customer_id, 'House 1, Road 2', $order->full_name] as $secret) {
            $page->assertDontSee($secret, false);
        }
        expect(json_encode($view['statusHistory']))->not->toContain('actor')->and(json_encode($view))->not->toContain($order->id);
    });

    it('shows three separate badges and never derives one status from another (acceptance 23, test 17)', function () {
        $order = lookupOrder($this);

        $page = lookup($this, $order->order_number, '01712345678')->assertOk();

        expect(substr_count($page->getContent(), 'data-status="order"'))->toBe(1)
            ->and(substr_count($page->getContent(), 'data-status="payment"'))->toBe(1)
            ->and(substr_count($page->getContent(), 'data-status="shipment"'))->toBe(1);
        // A delivered COD order still shows payment Pending Collection (5.21.3): the two are independent.
        [$delivered] = $this->makeOrder(M::COD, O::DELIVERED, P::PENDING_COLLECTION, S::DELIVERED, attributes: ['phone_number' => '01788888888']);
        lookup($this, $delivered->order_number, '01788888888')->assertSee('Delivered')->assertSee('Pending Collection');
    });

    it('shows the shipment, the courier and the tracking id once a parcel exists, with a safe link', function () {
        $order = $this->parcelOrder(S::IN_TRANSIT);
        DB::table('orders')->where('id', $order->id)->update(['phone_number' => '01712345678']);
        DB::table('shipments')->where('order_id', $order->id)->update(['tracking_url' => 'https://track.example.com/CN-LIVE-1']);

        lookup($this, $order->order_number, '01712345678')->assertOk()
            ->assertSee('CN-LIVE-1')->assertSee('Fake Express')->assertSee('In Transit')
            ->assertSee('href="https://track.example.com/CN-LIVE-1"', false)->assertDontSee('Shipment: Not yet created');
    });

    it('refuses a non-https tracking link', function () {
        $order = $this->parcelOrder(S::IN_TRANSIT);
        DB::table('orders')->where('id', $order->id)->update(['phone_number' => '01712345678']);
        DB::table('shipments')->where('order_id', $order->id)->update(['tracking_url' => 'javascript:alert(1)']);

        lookup($this, $order->order_number, '01712345678')->assertOk()->assertDontSee('javascript:', false);
    });

    it('offers payment resubmission only for a bKash order that is pending or rejected (acceptance 11)', function () {
        [$bkash] = $this->makeOrder(M::BKASH, O::PENDING_CONFIRMATION, P::PENDING_VERIFICATION, attributes: ['phone_number' => '01711111111']);
        [$verified] = $this->makeOrder(M::BKASH, O::CONFIRMED, P::PAID_VERIFIED, attributes: ['phone_number' => '01722222222']);
        [$cod] = $this->makeOrder(M::COD, O::COD_VERIFICATION_PENDING, P::PENDING_COLLECTION, attributes: ['phone_number' => '01733333333']);

        lookup($this, $bkash->order_number, '01711111111')->assertSee('data-resubmit', false)->assertSee('payment-submission');
        lookup($this, $verified->order_number, '01722222222')->assertDontSee('data-resubmit', false);
        lookup($this, $cod->order_number, '01733333333')->assertDontSee('data-resubmit', false);
    });

    it('reports a purchase event id only after the order has been confirmed (spec 18)', function () {
        [$pending] = $this->makeOrder(M::COD, O::COD_VERIFICATION_PENDING, P::PENDING_COLLECTION, attributes: ['phone_number' => '01711111111']);
        [$confirmed] = $this->makeOrder(M::COD, O::PROCESSING, P::PENDING_COLLECTION, attributes: ['phone_number' => '01722222222']);
        App\Models\OrderStatusHistory::factory()->create(['order_id' => $confirmed->id, 'status_field' => App\Enums\StatusField::ORDER_STATUS, 'previous_status' => 'COD_VERIFICATION_PENDING', 'new_status' => 'CONFIRMED']);
        $service = app(CustomerOrderService::class);

        expect($service->guestLookup($pending->order_number, '01711111111')['purchaseEventId'])->toBeNull()
            ->and($service->guestLookup($confirmed->order_number, '01722222222')['purchaseEventId'])->toBe('purchase:'.$confirmed->order_number);
    });

    it('is noindex and public', function () {
        $this->get('/orders/lookup')->assertOk()->assertSee('noindex, nofollow', false)->assertSee('Look up your order');
    });

    it('answers a 429 over the limit with the shared message, the retry time and no sign whether the order exists (acceptance 16)', function () {
        config(['frabrilike.rate_limits.guest-order-lookup.max' => 3]);
        Illuminate\Support\Facades\Cache::flush();
        $order = lookupOrder($this);

        foreach (range(1, 3) as $i) {
            lookup($this, $order->order_number, '01899999999')->assertOk();
        }

        lookup($this, $order->order_number, '01899999999')->assertStatus(429)->assertHeader('Retry-After')
            ->assertSee('Too many attempts')->assertSee('data-retry-after', false)->assertDontSee(CustomerOrderService::NOT_FOUND);
    });
});

describe('order history (acceptance 17 to 20, tests 15, 16)', function () {
    function signedInWithOrders(object $test, int $count = 1): array
    {
        $user = User::factory()->customer()->create();
        $orders = (function () use ($user, $count) {
            return collect(range(1, $count))->map(fn () => $this->makeOrder(M::COD, O::PROCESSING, P::PENDING_COLLECTION, attributes: ['customer_id' => $user->customer_id])[0])->all();
        })->call($test);

        return [$user, $orders];
    }

    it('requires sign-in: a guest is redirected to login', function () {
        $this->get('/account/orders')->assertRedirect('/auth/login');
        $this->get('/account/orders/AB1234')->assertRedirect('/auth/login');
    });

    it('lists only the session customer\'s orders, newest first, with three badges per row', function () {
        [$user, $orders] = signedInWithOrders($this, 2);
        $stranger = lookupOrder($this, null, ['phone_number' => '01766666666']);

        $page = $this->actingAs($user, 'customer')->get('/account/orders')->assertOk();

        foreach ($orders as $o) {
            $page->assertSee($o->order_number);
        }
        $page->assertDontSee($stranger->order_number);
        expect(substr_count($page->getContent(), 'data-status-badges'))->toBe(2);
    });

    it('shows an empty state with a shop link', function () {
        $user = User::factory()->customer()->create();

        $this->actingAs($user, 'customer')->get('/account/orders')->assertOk()->assertSee('You have not placed any orders yet.')->assertSee('Shop now');
    });

    it('paginates the list', function () {
        config(['frabrilike.pagination.default_page_size' => 2]);
        [$user] = signedInWithOrders($this, 3);

        $this->actingAs($user, 'customer')->get('/account/orders')->assertOk()->assertSee('Page 1 of 2')->assertSee('rel="next"', false);
    });

    it('opens an own order by its number and returns the same 404 for another customer\'s and for a missing one (acceptance 18)', function () {
        [$user, [$mine]] = signedInWithOrders($this);
        $stranger = lookupOrder($this, null, ['phone_number' => '01766666666']);

        $this->actingAs($user, 'customer')->get('/account/orders/'.$mine->order_number)->assertOk()->assertSee($mine->order_number)->assertSee('House 1, Road 2');
        $a = $this->actingAs($user, 'customer')->get('/account/orders/'.$stranger->order_number);
        $b = $this->actingAs($user, 'customer')->get('/account/orders/ZZ9999');
        $a->assertNotFound();
        $b->assertNotFound();
        // The per-request CSP nonce (and the CSRF token) differ by design; everything else must be identical.
        $plain = fn ($r) => preg_replace(['/nonce="[^"]+"/', '/name="csrf-token" content="[^"]+"/'], '', $r->getContent());
        expect($plain($a))->toBe($plain($b))->and($a->getContent())->not->toContain($stranger->order_number);
    });

    it('lists orders placed as a guest once the account owns the customer record, with no data migration (acceptance 19, test 16)', function () {
        $customer = Customer::factory()->create();
        [$guestOrder] = $this->makeOrder(M::COD, O::PROCESSING, P::PENDING_COLLECTION, attributes: ['customer_id' => $customer->id]);
        $user = User::factory()->customer()->create(['customer_id' => $customer->id]);

        $this->actingAs($user, 'customer')->get('/account/orders')->assertOk()->assertSee($guestOrder->order_number);
    });

    it('shows "Shipment: Not yet created" and no Track Order button before a parcel exists (acceptance 20)', function () {
        [$user, [$order]] = signedInWithOrders($this);

        $this->actingAs($user, 'customer')->get('/account/orders/'.$order->order_number)->assertOk()
            ->assertSee('Shipment: Not yet created')->assertSee('Tracking: Not available yet')->assertDontSee('track-order/prefill');
    });

    it('shows a Track Order button once a parcel exists, and it pre-fills the public page without a URL parameter', function () {
        [$user, [$order]] = signedInWithOrders($this);
        $this->forceShipment($order, S::IN_TRANSIT, ['courier' => 'FAKECO', 'courier_order_id' => 'CN-LIVE-1']);

        $this->actingAs($user, 'customer')->get('/account/orders/'.$order->order_number)->assertOk()->assertSee('track-order/prefill')->assertSee('Track Order');
        $res = $this->actingAs($user, 'customer')->post('/track-order/prefill', ['order_number' => $order->order_number]);
        $res->assertRedirect('/track-order');
        expect($res->headers->get('Location'))->not->toContain('CN-LIVE-1');
        // One-time: it fills the input, does not submit, and is gone on the next load.
        $this->actingAs($user, 'customer')->get('/track-order')->assertOk()->assertSee('value="CN-LIVE-1"', false)->assertDontSee('data-tracking-id', false);
        $this->actingAs($user, 'customer')->get('/track-order')->assertDontSee('value="CN-LIVE-1"', false);
    });

    it('pre-fills nothing for an order that is not the customer\'s own, and needs a login', function () {
        [$user] = signedInWithOrders($this);
        $stranger = $this->parcelOrder(S::SHIPPED);

        $this->actingAs($user, 'customer')->post('/track-order/prefill', ['order_number' => $stranger->order_number])->assertRedirect('/track-order');
        $this->actingAs($user, 'customer')->get('/track-order')->assertDontSee('CN-LIVE-1');
    });

    it('needs a login to pre-fill', function () {
        $this->post('/track-order/prefill', ['order_number' => 'AB1234'])->assertRedirect('/auth/login');
    });

    it('shows a customer-safe progress timeline from status history only', function () {
        [$user, [$order]] = signedInWithOrders($this);
        App\Models\OrderStatusHistory::factory()->create(['order_id' => $order->id, 'status_field' => App\Enums\StatusField::ORDER_STATUS, 'previous_status' => 'COD_VERIFICATION_PENDING', 'new_status' => 'CONFIRMED', 'reason' => 'SECRET-REASON']);
        App\Models\OrderStatusHistory::factory()->create(['order_id' => $order->id, 'status_field' => App\Enums\StatusField::SHIPMENT_STATUS, 'previous_status' => 'NOT_CREATED', 'new_status' => 'CREATION_FAILED']);

        $this->actingAs($user, 'customer')->get('/account/orders/'.$order->order_number)->assertOk()
            ->assertSee('Order: Confirmed')->assertDontSee('SECRET-REASON')->assertDontSee('Creation Failed');
    });
});

describe('status labels and navigation (acceptance 21, test 17)', function () {
    it('maps every enum value to its 3.7 / 3.8 label from one map', function () {
        $labels = StatusLabels::all();

        expect($labels['order']['COD_VERIFICATION_PENDING'])->toBe('COD Verification Pending')
            ->and($labels['order']['PENDING_CONFIRMATION'])->toBe('Pending Confirmation')
            ->and($labels['shipment']['OUT_FOR_DELIVERY'])->toBe('Out for Delivery')
            ->and($labels['shipment']['NOT_CREATED'])->toBe('Not Created')
            ->and($labels['payment']['PENDING_COLLECTION'])->toBe('Pending Collection')
            ->and(status_label(S::IN_TRANSIT))->toBe('In Transit')
            ->and(status_label(null))->toBe('');
    });

    it('puts a link labelled exactly "Track Order" to /track-order in the header, the mobile menu and the footer (acceptance 21)', function () {
        $html = $this->get('/')->assertOk()->getContent();

        expect(substr_count($html, 'href="'.route('storefront.track-order').'"'))->toBeGreaterThanOrEqual(3)
            ->and(substr_count($html, '>Track Order</a>'))->toBeGreaterThanOrEqual(3);
    });

    it('does not promise tracking on the order confirmation before a shipment exists (acceptance 22)', function () {
        $order = lookupOrder($this);
        $page = $this->withSession(['checkout.placed.'.$order->id => now()->getTimestamp()])->get('/checkout/confirmation/'.$order->order_number)->assertOk();

        $page->assertSee('You can track your shipment once it has been created by the courier.')
            ->assertSee('Look up your order')->assertDontSee('Tracking ID:');
    });
});

describe('confirmation page ownership (security review)', function () {
    it('refuses a guest order confirmation to a browser that did not place it', function () {
        $order = lookupOrder($this);

        $this->get('/checkout/confirmation/'.$order->order_number)->assertNotFound();
    });
});
