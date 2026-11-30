<?php

use App\Enums\OrderStatus as O;
use App\Enums\PaymentMethod as M;
use App\Enums\PaymentStatus as P;
use App\Enums\ShipmentStatus as S;
use App\Models\AuditLog;
use App\Models\Coupon;
use App\Models\User;
use App\Services\Auth\PermissionService;
use App\Services\Courier\CourierCallException;
use App\Services\Courier\Data\CourierShipmentResult;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\CourierHelpers;
use Tests\Support\OrderStateHelpers;
use Tests\Support\StaffHelpers;

/*
| Spec 14 over the real routes, middleware, Form Requests, ShipmentService, OrderStateMachine and database (port of the
| legacy spec-14-courier courierShipment.api and shipmentSafety.api suites). The courier is a scriptable fake, so no
| outside call is ever made. Real adapters are covered in CourierAdapterTest.
*/

uses(RefreshDatabase::class, StaffHelpers::class, OrderStateHelpers::class, CourierHelpers::class);

beforeEach(function () {
    $this->admin = User::factory()->admin()->create(['must_change_password' => false]);
    $this->asStaff($this->admin);
    $this->fakeCouriers();
});

/** A Manager with exactly these extra grants, signed in instead of the Admin. */
function shipAsManager(object $test, string ...$keys): User
{
    $manager = User::factory()->create(['created_by' => $test->admin->id, 'must_change_password' => false]);
    foreach ($keys as $key) {
        app(PermissionService::class)->grant($manager->id, $key, $test->admin->id);
    }
    (fn () => $this->forgetGuards())->call($test);
    (fn () => $this->asStaff($manager))->call($test);

    return $manager;
}

describe('creating a shipment (acceptance 2 to 4, 13, tests 8, 9)', function () {
    it('takes a confirmed COD order NOT_CREATED, CREATING, CREATED, stores the parcel and the discounted cash amount', function () {
        $order = $this->shippableOrder(M::COD);

        $this->postJson($this->shipUrl($order), ['courierCode' => 'FAKECO'])
            ->assertOk()
            ->assertJsonPath('data.status', 'CREATED')
            ->assertJsonPath('data.courierCode', 'FAKECO')
            ->assertJsonPath('data.courierName', 'Fake Express')
            ->assertJsonPath('data.codAmount', 1060);

        $row = $this->shipmentRow($order);
        expect($row->courier_order_id)->toBe('CN000001')
            ->and((float) $row->cod_amount)->toBe(1060.0)
            ->and($row->created_with_courier_at)->not->toBeNull();
        expect($this->fake->created)->toHaveCount(1);

        // Each hop is an audited, historied state-machine transition.
        $hops = DB::table('order_status_history')->where('order_id', $order->id)->where('status_field', 'shipment_status')->orderBy('id')->get(['previous_status', 'new_status']);
        expect($hops->map(fn ($h) => "{$h->previous_status}>{$h->new_status}")->all())->toBe(['NOT_CREATED>CREATING', 'CREATING>CREATED']);
    });

    it('advances a CONFIRMED order to PROCESSING in the same step and leaves the payment alone (acceptance 13)', function () {
        $order = $this->shippableOrder(M::COD);

        $this->postJson($this->shipUrl($order), ['courierCode' => 'FAKECO'])->assertOk();

        expect($this->statuses($order))->toBe(['order' => 'PROCESSING', 'payment' => 'PENDING_COLLECTION', 'shipment' => 'CREATED']);

        $this->postJson($this->shipUrl($order, '/mark-shipped'))->assertOk()->assertJsonPath('data.status', 'SHIPPED');
        expect($this->statuses($order)['order'])->toBe('PROCESSING');
    });

    it('does not move an order that is already PROCESSING and adds no extra order history', function () {
        [$order] = $this->makeOrder(M::COD, O::PROCESSING, P::PENDING_COLLECTION);
        $before = DB::table('order_status_history')->where('order_id', $order->id)->where('status_field', 'order_status')->count();

        $this->postJson($this->shipUrl($order), ['courierCode' => 'FAKECO'])->assertOk();

        expect(DB::table('order_status_history')->where('order_id', $order->id)->where('status_field', 'order_status')->count())->toBe($before);
    });

    it('refuses an unverified bKash payment, then ships it after verification with nothing to collect (acceptance 3, test 8)', function () {
        [$order] = $this->makeOrder(M::BKASH, O::CONFIRMED, P::PENDING_VERIFICATION);

        $this->postJson($this->shipUrl($order), ['courierCode' => 'FAKECO'])->assertStatus(409)->assertJsonPath('error.code', 'PAYMENT_NOT_VERIFIED');
        expect($this->fake->created)->toBe([]);

        $this->forceStatuses($order, null, P::PAID_VERIFIED);
        $this->postJson($this->shipUrl($order), ['courierCode' => 'FAKECO'])->assertOk();

        expect($this->fake->created[0]->codAmount)->toBe('0.00')
            ->and($this->fake->created[0]->orderAmount)->toBe('1060.00')
            ->and((float) $this->shipmentRow($order)->cod_amount)->toBe(0.0);
    });

    it('refuses an order that is not Confirmed or Processing, without calling the courier', function () {
        [$order] = $this->makeOrder(M::COD, O::COD_VERIFICATION_PENDING, P::PENDING_COLLECTION);

        $this->postJson($this->shipUrl($order), ['courierCode' => 'FAKECO'])->assertStatus(409)->assertJsonPath('error.code', 'ORDER_NOT_READY_FOR_SHIPMENT');

        expect($this->fake->created)->toBe([])->and($this->shipmentRow($order)->shipment_status)->toBe('NOT_CREATED');
    });

    it('sends the DISCOUNTED total, never the subtotal, for COD and for prepaid bKash (acceptance 4, test 9)', function () {
        $coupon = Coupon::factory()->create();
        $discounted = ['subtotal' => '1000.00', 'discount_amount' => '260.00', 'shipping_amount' => '60.00', 'total_amount' => '800.00',
            'coupon_id' => $coupon->id, 'coupon_code' => $coupon->code, 'discount_type' => 'FIXED_AMOUNT', 'eligible_subtotal' => '1000.00'];

        $cod = $this->shippableOrder(M::COD, $discounted);
        $this->postJson($this->shipUrl($cod), ['courierCode' => 'FAKECO'])->assertOk();
        expect($this->fake->created[0]->orderAmount)->toBe('800.00')->and($this->fake->created[0]->codAmount)->toBe('800.00');

        $bkash = $this->shippableOrder(M::BKASH, $discounted);
        $this->postJson($this->shipUrl($bkash), ['courierCode' => 'FAKECO'])->assertOk();
        expect($this->fake->created[1]->orderAmount)->toBe('800.00')->and($this->fake->created[1]->codAmount)->toBe('0.00');
    });

    it('sends the order number, both address discriminators, the items, instructions and the parcel weight', function () {
        $order = $this->shippableOrder(M::COD, ['delivery_instructions' => 'Call before arriving']);
        DB::table('products')->whereIn('id', DB::table('order_items')->where('order_id', $order->id)->pluck('product_id'))->update(['weight_grams' => 300]);

        $this->postJson($this->shipUrl($order), ['courierCode' => 'FAKECO'])->assertOk();

        $sent = $this->fake->created[0];
        expect($sent->orderReference)->toBe($order->order_number)
            ->and($sent->recipient['area_unit_type'])->toBe('THANA')
            ->and($sent->recipient['ward_unit_type'])->toBe('WARD')
            ->and($sent->recipient['district'])->toBe('Dhaka')
            ->and($sent->deliveryInstructions)->toBe('Call before arriving')
            ->and($sent->items)->toHaveCount(1)
            ->and($sent->weightGrams)->toBe(600) // 300 g x quantity 2
            ->and((int) $this->shipmentRow($order)->declared_weight_grams)->toBe(600);
    });

    it('falls back to the configured default weight when a product has none', function () {
        $order = $this->shippableOrder(M::COD);

        $this->postJson($this->shipUrl($order), ['courierCode' => 'FAKECO'])->assertOk();

        expect($this->fake->created[0]->weightGrams)->toBe(500);
    });

    it('never stores the store order number as the courier id (acceptance 21)', function () {
        $order = $this->shippableOrder(M::COD);
        $this->fake->onCreate = fn ($req) => new CourierShipmentResult('PARCEL-'.$req->orderReference);

        $this->postJson($this->shipUrl($order), ['courierCode' => 'FAKECO'])->assertOk();

        $row = $this->shipmentRow($order);
        expect($row->courier_order_id)->not->toBe($order->order_number);
    });

    it('refuses an order with no complete delivery address before it reaches the courier', function () {
        $order = $this->shippableOrder(M::COD);
        DB::table('orders')->where('id', $order->id)->update(['detailed_address' => '']);

        $this->postJson($this->shipUrl($order), ['courierCode' => 'FAKECO'])->assertStatus(409)->assertJsonPath('error.code', 'ORDER_NOT_READY_FOR_SHIPMENT');

        expect($this->fake->created)->toBe([]);
    });

    it('builds the tracking link on the server from the registry template', function () {
        $order = $this->shippableOrder(M::COD);
        DB::table('couriers')->where('code', 'FAKECO')->update(['tracking_url_template' => 'https://track.example/p/{trackingId}']);

        $this->postJson($this->shipUrl($order), ['courierCode' => 'FAKECO'])->assertOk()->assertJsonPath('data.trackingUrl', 'https://track.example/p/CN000001');
    });
});

describe('the CREATING lock (acceptance 5 to 7, test 1)', function () {
    it('answers a second create while the first is CREATING with SHIPMENT_CREATION_IN_PROGRESS and calls the courier once', function () {
        $order = $this->shippableOrder(M::COD);
        $second = null;
        $this->fake->onCreate = function ($req) use ($order, &$second) {
            // The first request is mid-call: its committed CREATING row is the lock.
            $second = $this->postJson($this->shipUrl($order), ['courierCode' => 'FAKECO']);

            return new CourierShipmentResult('CN-ONCE');
        };

        $this->postJson($this->shipUrl($order), ['courierCode' => 'FAKECO'])->assertOk();

        $second->assertStatus(409)->assertJsonPath('error.code', 'SHIPMENT_CREATION_IN_PROGRESS');
        expect($this->fake->created)->toHaveCount(1);
        expect(DB::table('shipments')->where('order_id', $order->id)->count())->toBe(1);
    });

    it('rejects create, retry and change-courier on a shipment another process left CREATING, with no courier call', function () {
        $order = $this->shippableOrder(M::COD);
        $this->forceShipment($order, S::CREATING, ['courier' => 'FAKECO', 'creating_started_at' => now()->format('Y-m-d H:i:s.u')]);

        foreach ([['', ['courierCode' => 'FAKE2']], ['/retry', []], ['/change-courier', ['courierCode' => 'FAKE2']]] as [$suffix, $body]) {
            $this->postJson($this->shipUrl($order, $suffix), $body)->assertStatus(409)->assertJsonPath('error.code', 'SHIPMENT_CREATION_IN_PROGRESS');
        }
        expect($this->fake->created)->toBe([]);
    });

    it('answers a create for a shipment already CREATED with SHIPMENT_ALREADY_EXISTS and no courier call (acceptance 7, test 2)', function () {
        $order = $this->shippableOrder(M::COD);
        $this->postJson($this->shipUrl($order), ['courierCode' => 'FAKECO'])->assertOk();

        $this->postJson($this->shipUrl($order), ['courierCode' => 'FAKE2'])->assertStatus(409)->assertJsonPath('error.code', 'SHIPMENT_ALREADY_EXISTS');

        expect($this->fake->created)->toHaveCount(1);
    });
});

describe('a courier failure never cascades (acceptance 8, 9, tests 3, 4, 7)', function () {
    it('records the failure on the shipment only: order and payment unchanged, nothing shipped', function () {
        $order = $this->shippableOrder(M::BKASH);
        $this->fake->onCreate = fn () => throw new CourierCallException('Courier said no.', 422);

        $this->postJson($this->shipUrl($order), ['courierCode' => 'FAKECO'])->assertStatus(502)->assertJsonPath('error.code', 'COURIER_REQUEST_FAILED');

        $row = $this->shipmentRow($order);
        expect($row->shipment_status)->toBe('CREATION_FAILED')
            ->and($row->courier_error)->toBe('Courier said no.')
            ->and($row->courier_error_at)->not->toBeNull()
            ->and($row->last_error_courier)->toBe('FAKECO')
            ->and($row->shipped_at)->toBeNull()
            ->and($this->statuses($order)['order'])->toBe('CONFIRMED')
            ->and($this->statuses($order)['payment'])->toBe('PAID_VERIFIED');
    });

    it('keeps a COD order CONFIRMED with its payment pending after a failed creation', function () {
        $order = $this->shippableOrder(M::COD);
        $this->fake->onCreate = fn () => throw new CourierCallException('Down.', 503);

        $this->postJson($this->shipUrl($order), ['courierCode' => 'FAKECO'])->assertStatus(502);

        expect($this->statuses($order))->toBe(['order' => 'CONFIRMED', 'payment' => 'PENDING_COLLECTION', 'shipment' => 'CREATION_FAILED']);
    });

    it('makes exactly one courier call after a timeout: there is no automatic retry (acceptance 9, test 4)', function () {
        $order = $this->shippableOrder(M::COD);
        $this->fake->onCreate = fn () => throw new CourierCallException('Could not be reached.');

        $this->postJson($this->shipUrl($order), ['courierCode' => 'FAKECO'])->assertStatus(502);

        expect($this->fake->created)->toHaveCount(1)->and($this->courierCalls($order, 'CREATE'))->toBe(1);
    });

    it('treats an unexpected exception as a failure with an unknown outcome and a generic message', function () {
        $order = $this->shippableOrder(M::COD);
        $this->fake->onCreate = fn () => throw new RuntimeException('SQLSTATE secret leak');

        $response = $this->postJson($this->shipUrl($order), ['courierCode' => 'FAKECO'])->assertStatus(502);

        expect($response->json('error.message'))->not->toContain('SQLSTATE')
            ->and($this->shipmentRow($order)->creation_outcome_unknown)->toBe(1)
            ->and($this->shipmentRow($order)->courier_error)->not->toContain('SQLSTATE');
    });

    it('cannot reach SHIPPED from CREATION_FAILED (acceptance 12, test 7)', function () {
        $order = $this->shippableOrder(M::COD);
        $this->fake->onCreate = fn () => throw new CourierCallException('No.', 422);
        $this->postJson($this->shipUrl($order), ['courierCode' => 'FAKECO'])->assertStatus(502);

        $this->postJson($this->shipUrl($order, '/mark-shipped'))->assertStatus(409)->assertJsonPath('error.code', 'INVALID_TRANSITION');

        expect($this->shipmentRow($order)->shipment_status)->toBe('CREATION_FAILED');
    });

    it('records the failed call with its outcome and a sanitized message, and no customer data', function () {
        $order = $this->shippableOrder(M::COD);
        $this->fake->onCreate = fn () => throw new CourierCallException('Rejected by courier.', 422);

        $this->postJson($this->shipUrl($order), ['courierCode' => 'FAKECO'])->assertStatus(502);

        $call = DB::table('courier_requests')->where('operation', 'CREATE')->first();
        expect((bool) $call->succeeded)->toBeFalse()
            ->and($call->http_status)->toBe(422)
            ->and($call->error_message)->toBe('Rejected by courier.')
            ->and($call->request_digest)->toMatch('/^[0-9a-f]{64}$/')
            ->and(json_encode($call))->not->toContain($order->full_name)->not->toContain($order->phone_number)->not->toContain('Gulshan');
    });
});

describe('retry and change courier (acceptance 10, 11, tests 5, 6)', function () {
    beforeEach(function () {
        $this->order = $this->shippableOrder(M::COD);
        $this->fake->onCreate = fn () => throw new CourierCallException('Rejected.', 422);
        $this->postJson($this->shipUrl($this->order), ['courierCode' => 'FAKECO'])->assertStatus(502);
        $this->fake->onCreate = null;
    });

    it('retries from CREATION_FAILED with the same courier and succeeds', function () {
        $this->postJson($this->shipUrl($this->order, '/retry'))->assertOk()->assertJsonPath('data.status', 'CREATED')->assertJsonPath('data.courierCode', 'FAKECO');

        expect($this->statuses($this->order)['order'])->toBe('PROCESSING');
    });

    it('creates through a different courier and records it, reusing the one creation path', function () {
        $this->postJson($this->shipUrl($this->order, '/change-courier'), ['courierCode' => 'FAKE2'])->assertOk()->assertJsonPath('data.courierCode', 'FAKE2');

        expect($this->shipmentRow($this->order)->courier)->toBe('FAKE2');
    });

    it('refuses retry from every state except CREATION_FAILED', function (S $state) {
        $order = $this->shippableOrder(M::COD);
        $this->forceShipment($order, $state, in_array($state, [S::CREATING], true) ? ['creating_started_at' => now()->format('Y-m-d H:i:s.u')] : []);

        $this->postJson($this->shipUrl($order, '/retry'))->assertStatus(409);
    })->with([S::NOT_CREATED, S::CREATED, S::SHIPPED, S::DELIVERED]);

    it('answers an unknown or disabled courier with COURIER_UNAVAILABLE and keeps the shipment failed', function () {
        $this->postJson($this->shipUrl($this->order, '/change-courier'), ['courierCode' => 'NOSUCH'])->assertStatus(400)->assertJsonPath('error.code', 'COURIER_UNAVAILABLE');
        DB::table('couriers')->where('code', 'FAKE2')->update(['is_enabled' => false]);
        $this->postJson($this->shipUrl($this->order, '/change-courier'), ['courierCode' => 'FAKE2'])->assertStatus(400)->assertJsonPath('error.code', 'COURIER_UNAVAILABLE');

        expect($this->shipmentRow($this->order)->shipment_status)->toBe('CREATION_FAILED');
    });

    it('rejects a malformed or missing courier code and unknown fields', function () {
        $this->postJson($this->shipUrl($this->order, '/change-courier'), ['courierCode' => 'bad code'])->assertStatus(400);
        $this->postJson($this->shipUrl($this->order, '/change-courier'), [])->assertStatus(400);
        $this->postJson($this->shipUrl($this->order, '/retry'), ['courierCode' => 'FAKE2'])->assertStatus(400);
    });
});

describe('an unknown outcome (04-courier 4.11, ambiguous failure)', function () {
    beforeEach(function () {
        $this->order = $this->shippableOrder(M::COD);
        $this->fake->onCreate = fn () => throw new CourierCallException('Could not be reached.');
        $this->postJson($this->shipUrl($this->order), ['courierCode' => 'FAKECO'])->assertStatus(502);
        $this->fake->onCreate = null;
    });

    it('needs a person to confirm there is no parcel before a retry, and makes no courier call until then', function () {
        $this->postJson($this->shipUrl($this->order, '/retry'))->assertStatus(409)->assertJsonPath('error.code', 'PARCEL_MAY_EXIST');
        expect($this->fake->created)->toHaveCount(1);

        $this->postJson($this->shipUrl($this->order, '/retry'), ['confirmNoExistingParcel' => true])->assertOk();
        expect($this->fake->created)->toHaveCount(2);
    });

    it('guards change-courier the same way', function () {
        $this->postJson($this->shipUrl($this->order, '/change-courier'), ['courierCode' => 'FAKE2'])->assertStatus(409)->assertJsonPath('error.code', 'PARCEL_MAY_EXIST');
        $this->postJson($this->shipUrl($this->order, '/change-courier'), ['courierCode' => 'FAKE2', 'confirmNoExistingParcel' => true])->assertOk();
    });

    it('requires the confirmation flag to be a real boolean', function () {
        $this->postJson($this->shipUrl($this->order, '/retry'), ['confirmNoExistingParcel' => 'sure'])->assertStatus(400);
    });

    it('shows the duplicate warning in the view only when the failed courier cannot be searched by order number', function () {
        $this->getJson($this->shipUrl($this->order))->assertJsonPath('data.outcomeUnknown', true)->assertJsonPath('data.retryMayDuplicate', true);

        DB::table('couriers')->where('code', 'FAKECO')->update(['supports_reference_lookup' => true]);
        $this->getJson($this->shipUrl($this->order))->assertJsonPath('data.retryMayDuplicate', false);
    });

    it('adopts a parcel the courier already holds, with NO second create call, when it can look one up (acceptance of 4.11)', function () {
        DB::table('couriers')->where('code', 'FAKECO')->update(['supports_reference_lookup' => true]);
        $this->fake->existingParcel = new CourierShipmentResult('CN-EXISTING');

        $this->postJson($this->shipUrl($this->order, '/retry'))->assertOk();

        expect($this->shipmentRow($this->order)->courier_order_id)->toBe('CN-EXISTING')
            ->and($this->fake->created)->toHaveCount(1) // only the original failed attempt
            ->and($this->fake->lookups)->toBe([$this->order->order_number]);
    });

    it('creates the parcel when the lookup finds nothing', function () {
        DB::table('couriers')->where('code', 'FAKECO')->update(['supports_reference_lookup' => true]);

        $this->postJson($this->shipUrl($this->order, '/retry'))->assertOk();

        expect($this->fake->created)->toHaveCount(2)->and($this->shipmentRow($this->order)->courier_order_id)->toBe('CN000001');
    });

    it('does not look a parcel up at a courier that cannot be searched', function () {
        $this->postJson($this->shipUrl($this->order, '/retry'), ['confirmNoExistingParcel' => true])->assertOk();

        expect($this->fake->lookups)->toBe([]);
    });

    it('still needs confirmation when switching away from a courier that can be searched (the new one cannot see the old parcel)', function () {
        DB::table('couriers')->where('code', 'FAKECO')->update(['supports_reference_lookup' => true]);

        $this->postJson($this->shipUrl($this->order, '/change-courier'), ['courierCode' => 'FAKE2'])->assertStatus(409)->assertJsonPath('error.code', 'PARCEL_MAY_EXIST');
    });

    it('a definite 4xx rejection needs no confirmation to retry', function () {
        $order = $this->shippableOrder(M::COD);
        $this->fake->onCreate = fn () => throw new CourierCallException('Bad phone.', 422);
        $this->postJson($this->shipUrl($order), ['courierCode' => 'FAKECO'])->assertStatus(502);
        $this->fake->onCreate = null;

        $this->postJson($this->shipUrl($order, '/retry'))->assertOk();
    });
});

describe('linking a parcel that already exists', function () {
    beforeEach(function () {
        $this->order = $this->shippableOrder(M::COD);
        $this->fake->onCreate = fn () => throw new CourierCallException('Could not be reached.');
        $this->postJson($this->shipUrl($this->order), ['courierCode' => 'FAKECO'])->assertStatus(502);
        $this->fake->onCreate = null;
    });

    it('verifies with the courier, then CREATION_FAILED, CREATING, CREATED, advances the order, and makes no create call', function () {
        $this->postJson($this->shipUrl($this->order, '/link'), ['courierOrderId' => 'CN-FOUND-1'])->assertOk()->assertJsonPath('data.status', 'CREATED');

        expect($this->shipmentRow($this->order)->courier_order_id)->toBe('CN-FOUND-1')
            ->and($this->statuses($this->order)['order'])->toBe('PROCESSING')
            ->and($this->fake->created)->toHaveCount(1);
    });

    it('refuses a parcel the courier reports for a different order and restores the failure exactly', function () {
        $this->fake->details = new App\Services\Courier\Data\NormalizedTracking(S::CREATED, [], null, null, 'ZZ9999');

        $this->postJson($this->shipUrl($this->order, '/link'), ['courierOrderId' => 'CN-OTHER'])->assertStatus(400)->assertJsonPath('error.code', 'PARCEL_ORDER_MISMATCH');

        $row = $this->shipmentRow($this->order);
        expect($row->shipment_status)->toBe('CREATION_FAILED')->and($row->creation_outcome_unknown)->toBe(1)->and($row->courier_order_id)->toBeNull();
    });

    it('refuses an id the courier cannot confirm', function () {
        $this->fake->detailsFail = new CourierCallException('Not found.', 404);

        $this->postJson($this->shipUrl($this->order, '/link'), ['courierOrderId' => 'CN-GHOST'])->assertStatus(400)->assertJsonPath('error.code', 'PARCEL_NOT_VERIFIED');

        expect($this->shipmentRow($this->order)->shipment_status)->toBe('CREATION_FAILED');
    });

    it('still links a parcel whose status merely has no mapping (the parcel exists)', function () {
        $this->fake->detailsFail = new CourierCallException('Unmapped.', null, null, true);

        $this->postJson($this->shipUrl($this->order, '/link'), ['courierOrderId' => 'CN-ODD-1'])->assertOk();
    });

    it('never links one consignment to two orders', function () {
        $this->postJson($this->shipUrl($this->order, '/link'), ['courierOrderId' => 'CN-DUP-1'])->assertOk();
        $other = $this->shippableOrder(M::COD);
        $this->fake->onCreate = fn () => throw new CourierCallException('Could not be reached.');
        $this->postJson($this->shipUrl($other), ['courierCode' => 'FAKECO'])->assertStatus(502);

        $this->postJson($this->shipUrl($other, '/link'), ['courierOrderId' => 'CN-DUP-1'])->assertStatus(409)->assertJsonPath('error.code', 'PARCEL_ALREADY_LINKED');
    });

    it('rejects a malformed id and any state other than CREATION_FAILED', function () {
        $this->postJson($this->shipUrl($this->order, '/link'), ['courierOrderId' => 'ab'])->assertStatus(400);
        $this->postJson($this->shipUrl($this->order, '/link'), ['courierOrderId' => 'bad id!!'])->assertStatus(400);

        $fresh = $this->shippableOrder(M::COD);
        $this->postJson($this->shipUrl($fresh, '/link'), ['courierOrderId' => 'CN-FRESH-1'])->assertStatus(409);
    });
});

describe('interrupted creations (recovery)', function () {
    it('turns a CREATING row past the limit into CREATION_FAILED with an unknown outcome, and leaves a fresh one alone', function () {
        $stale = $this->shippableOrder(M::COD);
        $this->forceShipment($stale, S::CREATING, ['courier' => 'FAKECO', 'creating_started_at' => now()->subMinutes(30)->format('Y-m-d H:i:s.u')]);
        $fresh = $this->shippableOrder(M::COD);
        $this->forceShipment($fresh, S::CREATING, ['courier' => 'FAKECO', 'creating_started_at' => now()->format('Y-m-d H:i:s.u')]);

        $this->artisan('shipments:recover-stuck')->assertSuccessful();

        $row = $this->shipmentRow($stale);
        expect($row->shipment_status)->toBe('CREATION_FAILED')->and($row->creation_outcome_unknown)->toBe(1)->and($row->courier_error)->toContain('interrupted')
            ->and($this->shipmentRow($fresh)->shipment_status)->toBe('CREATING');
        expect(DB::table('order_status_history')->where('order_id', $stale->id)->where('new_status', 'CREATION_FAILED')->value('actor_type'))->toBe('SYSTEM');
    });

    it('recovers the moment someone opens the shipment, without waiting for the schedule', function () {
        $order = $this->shippableOrder(M::COD);
        $this->forceShipment($order, S::CREATING, ['courier' => 'FAKECO', 'creating_started_at' => now()->subMinutes(30)->format('Y-m-d H:i:s.u')]);

        $this->getJson($this->shipUrl($order))->assertJsonPath('data.status', 'CREATION_FAILED')->assertJsonPath('data.outcomeUnknown', true);
    });

    it('reports a fresh CREATING row as creating, with when it began', function () {
        $order = $this->shippableOrder(M::COD);
        $this->forceShipment($order, S::CREATING, ['courier' => 'FAKECO', 'creating_started_at' => now()->format('Y-m-d H:i:s.u')]);

        $this->getJson($this->shipUrl($order))->assertJsonPath('data.status', 'CREATING')->assertJsonPath('data.creatingSince', fn ($v) => $v !== null);
    });

    it('still records a parcel the courier created after the row was recovered (the parcel is real)', function () {
        $order = $this->shippableOrder(M::COD);
        $this->fake->onCreate = function () use ($order) {
            // While the courier call is running, the recovery sweep decides this attempt is dead.
            DB::table('shipments')->where('order_id', $order->id)->update(['creating_started_at' => now()->subMinutes(30)->format('Y-m-d H:i:s.u')]);
            $this->artisan('shipments:recover-stuck');

            return new CourierShipmentResult('CN-LATE-1');
        };

        $this->postJson($this->shipUrl($order), ['courierCode' => 'FAKECO'])->assertOk();

        expect($this->shipmentRow($order)->shipment_status)->toBe('CREATED')->and($this->shipmentRow($order)->courier_order_id)->toBe('CN-LATE-1');
    });
});

describe('hand-over', function () {
    it('marks CREATED as SHIPPED, stamps shipped_at and writes the actor to the history', function () {
        $order = $this->shippableOrder(M::COD);
        $this->postJson($this->shipUrl($order), ['courierCode' => 'FAKECO'])->assertOk();

        $this->postJson($this->shipUrl($order, '/mark-shipped'))->assertOk();

        expect($this->shipmentRow($order)->shipped_at)->not->toBeNull();
        $row = DB::table('order_status_history')->where('order_id', $order->id)->where('new_status', 'SHIPPED')->first();
        expect($row->actor_user_id)->toBe($this->admin->id);
    });

    it('refuses to mark a shipment that was never created', function () {
        $order = $this->shippableOrder(M::COD);

        $this->postJson($this->shipUrl($order, '/mark-shipped'))->assertStatus(409)->assertJsonPath('error.code', 'INVALID_TRANSITION');
    });
});

describe('permissions (acceptance 20, test 15)', function () {
    it('lets a default Manager list couriers and create a shipment, but not reconfigure a provider', function () {
        shipAsManager($this);
        $order = $this->shippableOrder(M::COD);

        $this->getJson('/admin/couriers')->assertOk();
        $this->postJson($this->shipUrl($order), ['courierCode' => 'FAKECO'])->assertOk();
        $this->getJson('/admin/courier-config')->assertStatus(403)->assertJsonPath('error.code', 'FORBIDDEN');
        $this->patchJson('/admin/courier-config/FAKECO', ['isEnabled' => false])->assertStatus(403);
        $this->get('/admin/settings/couriers')->assertStatus(403);

        app(PermissionService::class)->grant(auth('admin')->id(), 'courier.manage', $this->admin->id);
        $this->getJson('/admin/courier-config')->assertOk();
    });

    it('checks each permission on its own route', function () {
        $manager = shipAsManager($this);
        $order = $this->shippableOrder(M::COD);
        $this->fake->onCreate = fn () => throw new CourierCallException('No.', 422);
        $this->postJson($this->shipUrl($order), ['courierCode' => 'FAKECO'])->assertStatus(502);
        $this->fake->onCreate = null;

        // Without shipment.retry: retry and link are refused, change-courier still works. (A Yes-tier permission is
        // withdrawn by changing the matrix row, since a Manager cannot be denied what the matrix gives every Manager.)
        DB::table('permissions')->where('key', 'shipment.retry')->update(['manager_tier' => 'NO']);
        app(PermissionService::class)->forget($manager->id);
        $this->postJson($this->shipUrl($order, '/retry'))->assertStatus(403);
        $this->postJson($this->shipUrl($order, '/link'), ['courierOrderId' => 'CN-X-1234'])->assertStatus(403);
        $this->postJson($this->shipUrl($order, '/change-courier'), ['courierCode' => 'FAKE2'])->assertOk();
    });

    it('needs courier.select as well as shipment.create to create', function () {
        $manager = shipAsManager($this);
        DB::table('permissions')->where('key', 'courier.select')->update(['manager_tier' => 'NO']);
        app(PermissionService::class)->forget($manager->id);
        $order = $this->shippableOrder(M::COD);

        $this->postJson($this->shipUrl($order), ['courierCode' => 'FAKECO'])->assertStatus(403);
        $this->getJson('/admin/couriers')->assertStatus(403);
        expect($this->fake->created)->toBe([]);
    });

    it('turns every endpoint into 401 without a session', function () {
        $order = $this->shippableOrder(M::COD);
        $this->forgetGuards();
        $this->app['auth']->guard('admin')->logout();

        $this->getJson('/admin/couriers')->assertStatus(401);
        $this->getJson($this->shipUrl($order))->assertStatus(401);
        $this->postJson($this->shipUrl($order), ['courierCode' => 'FAKECO'])->assertStatus(401);
        $this->patchJson('/admin/courier-config/FAKECO', ['isEnabled' => false])->assertStatus(401);
    });

    it('answers an unknown order with 404', function () {
        $this->getJson('/admin/orders/ZZZZZZ/shipment')->assertStatus(404);
        $this->postJson('/admin/orders/ZZZZZZ/shipment', ['courierCode' => 'FAKECO'])->assertStatus(404);
    });
});

describe('the view contract (spec 14 contract additions)', function () {
    it('returns exactly the ShipmentView keys, never a raw provider field', function () {
        $order = $this->shippableOrder(M::COD);
        $this->postJson($this->shipUrl($order), ['courierCode' => 'FAKECO'])->assertOk();

        $data = $this->getJson($this->shipUrl($order))->json('data');

        expect(array_keys($data))->toEqualCanonicalizing([
            'status', 'courierCode', 'courierName', 'courierOrderId', 'trackingUrl', 'codAmount', 'declaredWeightGrams', 'createdWithCourierAt',
            'shippedAt', 'cancelledWithCourierAt', 'lastError', 'lastErrorAt', 'lastErrorCourier', 'outcomeUnknown', 'retryMayDuplicate',
            'creatingSince', 'syncProblem', 'syncProblemAt', 'statusChangedAt', 'allowedActions',
        ]);
    });

    it('derives allowedActions from state, readiness and the actor, in one place', function () {
        $ready = $this->shippableOrder(M::COD);
        $this->getJson($this->shipUrl($ready))->assertJsonPath('data.status', 'NOT_CREATED')->assertJsonPath('data.allowedActions', ['CREATE_SHIPMENT']);

        [$notReady] = $this->makeOrder(M::COD, O::COD_VERIFICATION_PENDING, P::PENDING_COLLECTION);
        $this->getJson($this->shipUrl($notReady))->assertJsonPath('data.allowedActions', []);

        $this->postJson($this->shipUrl($ready), ['courierCode' => 'FAKECO'])->assertOk();
        $this->getJson($this->shipUrl($ready))->assertJsonPath('data.allowedActions', ['MARK_SHIPPED']);

        shipAsManager($this);
        $this->getJson($this->shipUrl($ready))->assertJsonPath('data.allowedActions', ['MARK_SHIPPED']);
    });

    it('lists Pathao and Steadfast from the seed as exactly {code, name}, enabled only, in display order', function () {
        DB::table('couriers')->whereIn('code', ['FAKECO', 'FAKE2'])->delete();

        $this->getJson('/admin/couriers')->assertOk()->assertExactJson(['data' => [['code' => 'PATHAO', 'name' => 'Pathao'], ['code' => 'STEADFAST', 'name' => 'Steadfast']]]);
    });

    it('makes a courier row selectable with no code change, and removes it again when disabled (acceptance 1, test 13)', function () {
        $codes = fn () => collect($this->getJson('/admin/couriers')->json('data'))->pluck('code')->all();
        expect($codes())->toContain('FAKECO');

        $order = $this->shippableOrder(M::COD);
        DB::table('couriers')->where('code', 'FAKECO')->update(['is_enabled' => false]);

        expect($codes())->not->toContain('FAKECO');
        $this->postJson($this->shipUrl($order), ['courierCode' => 'FAKECO'])->assertStatus(400)->assertJsonPath('error.code', 'COURIER_UNAVAILABLE');
    });

    it('serves the call history paginated, with no digest and no customer data', function () {
        $order = $this->shippableOrder(M::COD);
        $this->postJson($this->shipUrl($order), ['courierCode' => 'FAKECO'])->assertOk();

        $response = $this->getJson($this->shipUrl($order, '/requests'))->assertOk()->assertJsonPath('pagination.total', 1);

        expect(array_keys($response->json('data.0')))->toEqualCanonicalizing(['operation', 'succeeded', 'httpStatus', 'durationMs', 'errorMessage', 'createdAt'])
            ->and($response->json('data.0.operation'))->toBe('CREATE');
    });
});

describe('audit (acceptance 19, test 17)', function () {
    it('writes history and audit rows naming the actor, and one CREATE call row holding a digest only', function () {
        $order = $this->shippableOrder(M::COD);

        $this->postJson($this->shipUrl($order), ['courierCode' => 'FAKECO'])->assertOk();

        expect(AuditLog::query()->where('entity_id', $order->id)->where('action', 'shipment_created')->where('actor_user_id', $this->admin->id)->exists())->toBeTrue();
        expect($this->courierCalls($order, 'CREATE'))->toBe(1);
        $call = DB::table('courier_requests')->first();
        expect($call->request_digest)->toMatch('/^[0-9a-f]{64}$/')->and((bool) $call->succeeded)->toBeTrue();
    });
});
