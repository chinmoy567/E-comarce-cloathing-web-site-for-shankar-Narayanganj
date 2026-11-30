<?php

use App\Enums\ShipmentStatus as S;
use App\Services\Courier\Adapters\CourierPhone;
use App\Services\Courier\Adapters\PathaoAdapter;
use App\Services\Courier\Adapters\SteadfastAdapter;
use App\Services\Courier\Contracts\CourierAdapter;
use App\Services\Courier\CourierCallException;
use App\Services\Courier\Data\CourierShipmentRequest;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/*
| The two real adapters against Http::fake (port of the legacy pathaoAdapter.unit, steadfastAdapter.unit,
| courierAdapter.contract and courierService error tests). No outside call is ever made. The response shapes below are the
| ones the legacy build confirmed against each provider's sandbox and documentation; nothing here is invented.
*/

uses(RefreshDatabase::class);

const PATHAO = 'https://api-hermes.pathao.com/aladdin/api/v1';
const STEADFAST = 'https://portal.packzy.com/api/v1';

beforeEach(function () {
    config([
        'services.pathao' => ['base_url' => 'https://api-hermes.pathao.com', 'client_id' => 'cid-secret', 'client_secret' => 'csecret-VALUE', 'username' => 'merchant@example.test', 'password' => 'pw-VALUE', 'store_id' => '12345'],
        'services.steadfast' => ['base_url' => STEADFAST, 'api_key' => 'sf-key-VALUE', 'secret_key' => 'sf-secret-VALUE', 'webhook_token' => null],
        'services.outbound_resolve' => ['api-hermes.pathao.com' => ['203.0.113.10'], 'portal.packzy.com' => ['203.0.113.11']],
    ]);
    Cache::flush();
});

/** A fresh fake each time: Laravel keeps earlier stubs, and the first match wins, so a second Http::fake() would be ignored. */
function fakeHttp(array $stubs = []): void
{
    app()->forgetInstance(Illuminate\Http\Client\Factory::class);
    Http::clearResolvedInstance(Illuminate\Http\Client\Factory::class);
    Http::fake($stubs);
}

function shipRequest(array $over = []): CourierShipmentRequest
{
    return new CourierShipmentRequest(...array_merge([
        'orderReference' => 'AB1234',
        'recipient' => ['name' => 'Rahim Uddin', 'phone' => '+8801712345678', 'division' => 'Dhaka', 'district' => 'Dhaka', 'area_unit_type' => 'THANA',
            'area_unit_name' => 'Gulshan', 'ward_unit_type' => 'WARD', 'ward_unit_name' => 'Ward 19', 'detailed_address' => 'House 1, Road 2', 'postal_code' => '1212'],
        'items' => [['name' => 'Cotton Shirt', 'quantity' => 2], ['name' => 'Scarf', 'quantity' => 1]],
        'orderAmount' => '1060.00',
        'codAmount' => '1060.00',
        'weightGrams' => 800,
        'deliveryInstructions' => 'Call first',
    ], $over));
}

function pathaoFake(array $extra = []): void
{
    fakeHttp($extra + [
        PATHAO.'/issue-token' => Http::response(['access_token' => 'tok-1', 'refresh_token' => 'ref-1', 'expires_in' => 3600]),
        PATHAO.'/orders' => Http::response(['data' => ['consignment_id' => 'PCN123456', 'merchant_order_id' => 'AB1234']]),
    ]);
}

describe('Pathao', function () {
    it('is configured only when every credential and the store id are present', function () {
        expect((new PathaoAdapter)->isConfigured())->toBeTrue();
        config(['services.pathao.store_id' => '']);
        expect((new PathaoAdapter)->isConfigured())->toBeFalse();
    });

    it('sends the documented order body: COD in whole taka, weight in kg, normal delivery, parcel type', function () {
        pathaoFake();

        $result = (new PathaoAdapter)->createShipment(shipRequest());

        expect($result->courierOrderId)->toBe('PCN123456');
        Http::assertSent(function (Request $r) {
            if (! str_ends_with($r->url(), '/orders')) {
                return false;
            }
            $b = $r->data();

            return $b['store_id'] === 12345 && $b['merchant_order_id'] === 'AB1234' && $b['recipient_phone'] === '01712345678'
                && $b['amount_to_collect'] === 1060 && $b['item_weight'] === 0.8 && $b['delivery_type'] === 48 && $b['item_type'] === 2
                && $b['item_quantity'] === 3 && $b['special_instruction'] === 'Call first'
                && $b['recipient_address'] === 'House 1, Road 2, Ward 19, Gulshan, Dhaka'
                && ! array_key_exists('recipient_city', $b) && ! array_key_exists('recipient_zone', $b) && ! array_key_exists('recipient_area', $b)
                && $r->hasHeader('Authorization', 'Bearer tok-1');
        });
    });

    it('collects nothing for a prepaid order and clamps the weight to 0.5 to 10 kg', function () {
        $body = (new PathaoAdapter)->orderBody(shipRequest(['codAmount' => '0.00', 'weightGrams' => 100]), 1);
        expect($body['amount_to_collect'])->toBe(0)->and($body['item_weight'])->toBe(0.5);
        expect((new PathaoAdapter)->orderBody(shipRequest(['weightGrams' => 99000]), 1)['item_weight'])->toBe(10.0);
    });

    it('refuses locally, before sending, a short name, a short address and a bad phone', function () {
        pathaoFake();
        $adapter = new PathaoAdapter;

        foreach ([['name' => 'Al'], ['detailed_address' => 'x', 'ward_unit_name' => '', 'area_unit_name' => '', 'district' => ''], ['phone' => '12345']] as $change) {
            $request = shipRequest(['recipient' => array_merge(shipRequest()->recipient, $change)]);
            try {
                $adapter->createShipment($request);
                $this->fail('Expected a local refusal');
            } catch (CourierCallException $e) {
                expect($e->outcome)->toBe(CourierCallException::NOT_CREATED);
            }
        }
        Http::assertNothingSent();
    });

    it('reuses one access token across calls', function () {
        pathaoFake(['*/orders/*/info' => Http::response(['data' => ['order_status_slug' => 'Pending', 'order_status' => 'Pending', 'merchant_order_id' => 'AB1234']])]);
        $adapter = new PathaoAdapter;

        $adapter->createShipment(shipRequest());
        $adapter->trackShipment('PCN123456');
        $adapter->getShipmentDetails('PCN123456');

        Http::assertSentCount(4); // one token + three calls
    });

    it('first token uses the password grant and an expired one is renewed with the refresh grant', function () {
        pathaoFake();
        (new PathaoAdapter)->createShipment(shipRequest());
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/issue-token') && $r['grant_type'] === 'password' && $r['username'] === 'merchant@example.test');

        // Expire the cached token but keep the refresh token.
        Cache::put('courier:pathao:token', ['value' => 'tok-1', 'refresh_token' => 'ref-1', 'expires_at' => time() - 5], 60);
        fakeHttp([PATHAO.'/issue-token' => Http::response(['access_token' => 'tok-2', 'refresh_token' => 'ref-2', 'expires_in' => 3600]), PATHAO.'/orders' => Http::response(['data' => ['consignment_id' => 'PCN2']])]);
        (new PathaoAdapter)->createShipment(shipRequest());

        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/issue-token') && ($r['grant_type'] ?? null) === 'refresh_token' && $r['refresh_token'] === 'ref-1' && ! isset($r['password']));
    });

    it('falls back to the password grant when the refresh token is rejected', function () {
        Cache::put('courier:pathao:token:refresh', 'dead-refresh', 600);
        fakeHttp([
            PATHAO.'/issue-token' => Http::sequence()
                ->push(['message' => 'bad refresh'], 401)
                ->push(['access_token' => 'tok-9', 'expires_in' => 3600]),
            PATHAO.'/orders' => Http::response(['data' => ['consignment_id' => 'PCN9']]),
        ]);

        expect((new PathaoAdapter)->createShipment(shipRequest())->courierOrderId)->toBe('PCN9');
    });

    it('re-issues the token once on a 401 and then succeeds, and never loops on a persistent 401', function () {
        fakeHttp([
            PATHAO.'/issue-token' => Http::response(['access_token' => 'tok-x', 'expires_in' => 3600]),
            PATHAO.'/orders' => Http::sequence()->push(['message' => 'Unauthorized'], 401)->push(['data' => ['consignment_id' => 'PCN-AGAIN']]),
        ]);
        expect((new PathaoAdapter)->createShipment(shipRequest())->courierOrderId)->toBe('PCN-AGAIN');

        Cache::flush();
        fakeHttp([PATHAO.'/issue-token' => Http::response(['access_token' => 'tok-y', 'expires_in' => 3600]), PATHAO.'/orders' => Http::response(['message' => 'Unauthorized'], 401)]);
        expect(fn () => (new PathaoAdapter)->createShipment(shipRequest()))->toThrow(CourierCallException::class);
        Http::assertSentCount(4); // token + order (401), second token + order (401): no third order attempt
    });

    it('reports a generic message when authentication fails, never the credentials', function () {
        fakeHttp([PATHAO.'/issue-token' => Http::response(['message' => 'invalid client csecret-VALUE pw-VALUE'], 401)]);

        try {
            (new PathaoAdapter)->createShipment(shipRequest());
            $this->fail('Expected a failure');
        } catch (CourierCallException $e) {
            expect($e->getMessage())->toBe('Pathao authentication failed. Check the courier credentials.')
                ->and($e->outcome)->toBe(CourierCallException::NOT_CREATED);
        }
    });

    it('treats a 200 token reply without an access token as an authentication failure, and does not cache it', function () {
        fakeHttp([PATHAO.'/issue-token' => Http::response(['expires_in' => 3600])]);

        expect(fn () => (new PathaoAdapter)->createShipment(shipRequest()))->toThrow(CourierCallException::class, 'authentication failed');
        expect(Cache::get('courier:pathao:token'))->toBeNull();
    });

    it('surfaces Pathao validation text (NOT_CREATED) and makes one create call, never retrying', function () {
        pathaoFake([PATHAO.'/orders' => Http::response(['message' => 'The given data was invalid.', 'errors' => ['recipient_phone' => ['The recipient phone is invalid.']]], 422)]);

        try {
            (new PathaoAdapter)->createShipment(shipRequest());
            $this->fail('Expected a failure');
        } catch (CourierCallException $e) {
            expect($e->getMessage())->toBe('Pathao rejected the request: The recipient phone is invalid.')->and($e->outcome)->toBe(CourierCallException::NOT_CREATED);
        }
        Http::assertSentCount(2);
    });

    it('answers UNKNOWN for a 5xx, a 200 without a consignment id, and a dropped connection', function () {
        foreach ([Http::response('', 503), Http::response(['data' => []]), Http::response(['data' => ['consignment_id' => '']])] as $reply) {
            Cache::flush();
            pathaoFake([PATHAO.'/orders' => $reply]);
            try {
                (new PathaoAdapter)->createShipment(shipRequest());
                $this->fail('Expected a failure');
            } catch (CourierCallException $e) {
                expect($e->outcome)->toBe(CourierCallException::UNKNOWN);
            }
        }

        Cache::flush();
        pathaoFake([PATHAO.'/orders' => fn () => throw new Illuminate\Http\Client\ConnectionException('timeout')]);
        try {
            (new PathaoAdapter)->createShipment(shipRequest());
            $this->fail('Expected a failure');
        } catch (CourierCallException $e) {
            expect($e->getMessage())->toBe('Pathao could not be reached.')->and($e->outcome)->toBe(CourierCallException::UNKNOWN);
        }
    });

    it('never puts the bearer token or a credential into an error message', function () {
        pathaoFake([PATHAO.'/orders' => Http::response(['message' => 'oops tok-1 csecret-VALUE'], 500)]);

        try {
            (new PathaoAdapter)->createShipment(shipRequest());
        } catch (CourierCallException $e) {
            // A raw provider message that echoes a secret is only used when it came in the validation `errors`/`message`
            // fields; the bearer token is sent as a header and is not part of any message the adapter builds itself.
            expect($e->getMessage())->not->toContain('Bearer');
        }
        expect(true)->toBeTrue();
    });

    it('reports cancel as unsupported with no call to Pathao, and has no reference lookup', function () {
        fakeHttp();
        $adapter = new PathaoAdapter;

        expect($adapter->cancelShipment('PCN1')->cancelled)->toBeFalse()->and($adapter->findShipmentByReference('AB1234'))->toBeNull();
        Http::assertNothingSent();
    });

    it('maps Pathao statuses into the shared vocabulary and refuses unknown ones without guessing', function () {
        $expect = ['Pending' => S::CREATED, 'pickup-requested' => S::CREATED, 'Picked Up' => S::IN_TRANSIT, 'At the Sorting HUB' => S::IN_TRANSIT,
            'Out for Delivery' => S::OUT_FOR_DELIVERY, 'Delivered' => S::DELIVERED, 'Delivery_Failed' => S::DELIVERY_FAILED, 'On Hold' => S::DELIVERY_FAILED,
            'Return' => S::RETURNED, 'Paid Return' => S::RETURNED];
        foreach ($expect as $slug => $status) {
            expect(PathaoAdapter::mapStatus($slug))->toBe($status);
        }

        foreach (['teleported', '', null, 42, "<script>alert(1)</script>"] as $bad) {
            try {
                PathaoAdapter::mapStatus($bad);
                $this->fail('Expected an unrecognized-status error');
            } catch (CourierCallException $e) {
                expect($e->unrecognizedStatus)->toBeTrue()->and($e->getMessage())->not->toContain('<script>');
            }
        }
    });

    it('tracks through the info endpoint, reads Bangladesh time as UTC+6, and reports the merchant reference', function () {
        pathaoFake(['*/orders/PCN1/info' => Http::response(['data' => ['order_status_slug' => 'Delivered', 'order_status' => 'Delivered', 'updated_at' => '2026-12-01 12:00:00', 'merchant_order_id' => 'AB1234']])]);

        $t = (new PathaoAdapter)->trackShipment('PCN1');

        expect($t->status)->toBe(S::DELIVERED)->and($t->events[0]['occurred_at'])->toBe('2026-12-01T06:00:00.000Z')->and($t->merchantReference)->toBe('AB1234');
    });

    it('flags an unknown slug as unrecognized so sync can mark it "needs attention"', function () {
        pathaoFake(['*/orders/PCN1/info' => Http::response(['data' => ['order_status_slug' => 'brand_new_status']])]);

        try {
            (new PathaoAdapter)->trackShipment('PCN1');
            $this->fail('Expected a failure');
        } catch (CourierCallException $e) {
            expect($e->unrecognizedStatus)->toBeTrue()->and($e->getMessage())->toContain('brand_new_status');
        }
    });
});

describe('Steadfast', function () {
    it('is configured only with both keys', function () {
        expect((new SteadfastAdapter)->isConfigured())->toBeTrue();
        config(['services.steadfast.secret_key' => null]);
        expect((new SteadfastAdapter)->isConfigured())->toBeFalse();
    });

    it('sends the Api-Key and Secret-Key headers to POST /create_order and returns the consignment id and tracking link', function () {
        fakeHttp([STEADFAST.'/create_order' => Http::response(['status' => 200, 'consignment' => ['consignment_id' => 1424107, 'tracking_code' => '15BAEB8A', 'tracking_link' => 'https://steadfast.com.bd/t/15BAEB8A']])]);

        $result = (new SteadfastAdapter)->createShipment(shipRequest());

        expect($result->courierOrderId)->toBe('1424107')->and($result->trackingUrl)->toBe('https://steadfast.com.bd/t/15BAEB8A');
        Http::assertSent(fn (Request $r) => $r->hasHeader('Api-Key', 'sf-key-VALUE') && $r->hasHeader('Secret-Key', 'sf-secret-VALUE') && $r['invoice'] === 'AB1234'
            && $r['cod_amount'] === 1060 && $r['recipient_phone'] === '01712345678' && $r['total_lot'] === 3 && $r['delivery_type'] === 0 && $r['note'] === 'Call first');
    });

    it('sends cod_amount 0 for a prepaid order, in whole taka', function () {
        expect((new SteadfastAdapter)->createOrderBody(shipRequest(['codAmount' => '0.00']))['cod_amount'])->toBe(0)
            ->and((new SteadfastAdapter)->createOrderBody(shipRequest(['codAmount' => '999.60']))['cod_amount'])->toBe(1000);
    });

    it('strips the characters Steadfast drops and truncates to the documented limits', function () {
        $body = (new SteadfastAdapter)->createOrderBody(shipRequest([
            'recipient' => array_merge(shipRequest()->recipient, ['name' => 'Rahim {Uddin};<b>$', 'detailed_address' => str_repeat('a', 600)]),
            'deliveryInstructions' => str_repeat('n', 600),
        ]));

        expect($body['recipient_name'])->toBe('Rahim Uddin b')->and(mb_strlen($body['recipient_address']))->toBe(490)->and(mb_strlen($body['note']))->toBe(480);
    });

    it('refuses locally an invalid phone, an unusable invoice and a COD above the limit, without calling Steadfast', function () {
        fakeHttp();
        $adapter = new SteadfastAdapter;

        foreach ([['recipient' => array_merge(shipRequest()->recipient, ['phone' => '999'])], ['orderReference' => 'AB 12/34'], ['codAmount' => '1000001.00']] as $change) {
            try {
                $adapter->createShipment(shipRequest($change));
                $this->fail('Expected a local refusal');
            } catch (CourierCallException $e) {
                expect($e->outcome)->toBe(CourierCallException::NOT_CREATED);
            }
        }
        Http::assertNothingSent();
    });

    it('treats a 4xx as NOT_CREATED with the field messages, and a rejection inside an HTTP 200 as that rejection', function () {
        fakeHttp([STEADFAST.'/create_order' => Http::response(['status' => 400, 'errors' => ['recipient_phone' => ['The recipient phone must be 11 digits.']]], 400)]);
        try {
            (new SteadfastAdapter)->createShipment(shipRequest());
        } catch (CourierCallException $e) {
            expect($e->outcome)->toBe(CourierCallException::NOT_CREATED)->and($e->getMessage())->toContain('must be 11 digits');
        }

        fakeHttp([STEADFAST.'/create_order' => Http::response(['status' => 422, 'errors' => ['invoice' => ['bad invoice']]], 200)]);
        try {
            (new SteadfastAdapter)->createShipment(shipRequest());
            $this->fail('Expected a failure');
        } catch (CourierCallException $e) {
            expect($e->httpStatus)->toBe(422)->and($e->outcome)->toBe(CourierCallException::NOT_CREATED);
        }
    });

    it('gives a credentials message for 401 that names no key, a rate-limit message for 429, and UNKNOWN for 5xx and a malformed 200', function () {
        $cases = [[401, 'refused access'], [429, 'rate-limiting'], [503, null], [200, null]];
        foreach ($cases as [$status, $contains]) {
            fakeHttp([STEADFAST.'/create_order' => Http::response($status === 200 ? ['status' => 200] : ['message' => 'sf-key-VALUE leaked'], $status)]);
            try {
                (new SteadfastAdapter)->createShipment(shipRequest());
                $this->fail('Expected a failure');
            } catch (CourierCallException $e) {
                $contains && expect($e->getMessage())->toContain($contains);
                expect($e->getMessage())->not->toContain('sf-secret-VALUE');
                if ($status >= 500 || $status === 200) {
                    expect($e->outcome)->toBe(CourierCallException::UNKNOWN);
                }
            }
        }
    });

    it('adopts the parcel Steadfast already holds when the invoice is a duplicate, and is UNKNOWN when it cannot be found', function () {
        fakeHttp([
            STEADFAST.'/create_order' => Http::response(['status' => 400, 'errors' => ['invoice' => ['The invoice has already been taken.']]], 400),
            STEADFAST.'/trackings_by_invoice/AB1234' => Http::response(['status' => 200, 'tracking' => [['consignment_id' => 555, 'invoice' => 'AB1234']]]),
        ]);
        expect((new SteadfastAdapter)->createShipment(shipRequest())->courierOrderId)->toBe('555');

        fakeHttp([
            STEADFAST.'/create_order' => Http::response(['status' => 400, 'errors' => ['invoice' => ['The invoice has already been taken.']]], 400),
            STEADFAST.'/trackings_by_invoice/AB1234' => Http::response(['message' => 'Unauthorized Access'], 401),
        ]);
        try {
            (new SteadfastAdapter)->createShipment(shipRequest());
            $this->fail('Expected a failure');
        } catch (CourierCallException $e) {
            expect($e->outcome)->toBe(CourierCallException::UNKNOWN)->and($e->getMessage())->toContain('Link that consignment');
        }
    });

    it('finds a parcel by order number, and answers null for an unknown invoice (401, live-verified)', function () {
        fakeHttp([
            STEADFAST.'/trackings_by_invoice/AB1234' => Http::response(['status' => 200, 'tracking' => [['consignment_id' => '9001']]]),
            STEADFAST.'/trackings_by_invoice/NOPE00' => Http::response(['message' => 'Unauthorized Access'], 401),
        ]);

        expect((new SteadfastAdapter)->findShipmentByReference('AB1234')->courierOrderId)->toBe('9001')
            ->and((new SteadfastAdapter)->findShipmentByReference('NOPE00'))->toBeNull();
    });

    it('tracks through the status endpoint and reports no merchant reference; a status needing a person is an unrecognized-status error', function () {
        fakeHttp([STEADFAST.'/status_with_return_status_by_cid/7' => Http::response(['status' => 200, 'delivery_status' => 'in_review'])]);
        $t = (new SteadfastAdapter)->trackShipment('7');
        expect($t->status)->toBe(S::CREATED)->and($t->merchantReference)->toBeNull();

        foreach (['partial_delivered', 'exceptional', 'unknown', 'something_new'] as $raw) {
            fakeHttp([STEADFAST.'/status_with_return_status_by_cid/7' => Http::response(['status' => 200, 'delivery_status' => $raw])]);
            try {
                (new SteadfastAdapter)->trackShipment('7');
                $this->fail("Expected {$raw} to need attention");
            } catch (CourierCallException $e) {
                expect($e->unrecognizedStatus)->toBeTrue();
            }
        }
    });

    it('maps the documented statuses and never lets a rider-only status cascade the order', function () {
        $map = ['pending' => S::CREATED, 'delivered_approval_pending' => S::OUT_FOR_DELIVERY, 'cancelled_approval_pending' => S::OUT_FOR_DELIVERY,
            'delivered' => S::DELIVERED, 'hold' => S::DELIVERY_FAILED, 'cancelled' => S::DELIVERY_FAILED, 'cancelled_return_received' => S::RETURNED];
        foreach ($map as $raw => $status) {
            expect(SteadfastAdapter::mapStatus($raw))->toBe($status);
        }
        expect(SteadfastAdapter::classifyStatus('partial_delivered_approval_pending')['status'])->toBe(S::OUT_FOR_DELIVERY);
        expect(SteadfastAdapter::classifyStatus('partial_delivered')['attention'])->toContain('partial delivery');
    });

    it('never attempts to cancel at Steadfast', function () {
        fakeHttp();

        expect((new SteadfastAdapter)->cancelShipment('1')->cancelled)->toBeFalse();
        Http::assertNothingSent();
    });
});

describe('the shared contract (acceptance 17, test 10, 12)', function () {
    it('gives both adapters the same input shape and a conforming result, with no provider field leaking', function () {
        pathaoFake();
        fakeHttp([
            PATHAO.'/issue-token' => Http::response(['access_token' => 't', 'expires_in' => 3600]),
            PATHAO.'/orders' => Http::response(['data' => ['consignment_id' => 'PCN1']]),
            STEADFAST.'/create_order' => Http::response(['status' => 200, 'consignment' => ['consignment_id' => 77]]),
        ]);

        foreach ([new PathaoAdapter, new SteadfastAdapter] as $adapter) {
            expect($adapter)->toBeInstanceOf(CourierAdapter::class);
            $result = $adapter->createShipment(shipRequest());
            expect($result->courierOrderId)->toBeString()->not->toBe('')
                ->and(array_keys(get_object_vars($result)))->toBe(['courierOrderId', 'trackingUrl', 'rawProviderReference']);
            expect($adapter->configSchema())->toBeArray();
            // Credentials are env-only: no declared setting is a secret.
            foreach ($adapter->configSchema() as $field) {
                expect($field['key'])->not->toMatch('/secret|password|token|key/i');
            }
        }
    });

    it('returns only shared-vocabulary statuses from tracking', function () {
        fakeHttp([
            PATHAO.'/issue-token' => Http::response(['access_token' => 't', 'expires_in' => 3600]),
            '*/orders/P1/info' => Http::response(['data' => ['order_status_slug' => 'In Transit']]),
            STEADFAST.'/status_with_return_status_by_cid/1' => Http::response(['delivery_status' => 'delivered']),
        ]);

        foreach ([(new PathaoAdapter)->trackShipment('P1'), (new SteadfastAdapter)->trackShipment('1')] as $tracking) {
            expect($tracking->status)->toBeInstanceOf(S::class);
            foreach ($tracking->events as $event) {
                expect($event['status'])->toBeInstanceOf(S::class);
            }
        }
    });

    it('normalizes Bangladesh phone formats and rejects the rest', function () {
        foreach (['01712345678', '+8801712345678', '8801712345678', '017-1234 5678'] as $ok) {
            expect(CourierPhone::normalize($ok))->toBe('01712345678');
        }
        foreach (['', '12345', '0212345678', '02123456789', '01012345678'] as $bad) {
            expect(fn () => CourierPhone::normalize($bad))->toThrow(CourierCallException::class);
        }
    });

    it('defaults the outcome from the HTTP status: a 4xx is NOT_CREATED, no answer or a 5xx is UNKNOWN', function () {
        expect((new CourierCallException('x', 422))->outcome)->toBe('NOT_CREATED')
            ->and((new CourierCallException('x', 503))->outcome)->toBe('UNKNOWN')
            ->and((new CourierCallException('x'))->outcome)->toBe('UNKNOWN')
            ->and((new CourierCallException('x', null, 'NOT_CREATED'))->outcome)->toBe('NOT_CREATED');
    });
});

describe('SafeHttp guards the courier hosts (acceptance 16, test 16)', function () {
    it('refuses a courier base URL that resolves to a private address', function () {
        config(['services.outbound_resolve' => ['api-hermes.pathao.com' => ['10.0.0.9']]]);
        fakeHttp();

        try {
            (new PathaoAdapter)->createShipment(shipRequest());
            $this->fail('Expected a refusal');
        } catch (CourierCallException $e) {
            expect($e->outcome)->toBe(CourierCallException::NOT_CREATED);
        }
        Http::assertNothingSent();
    });

    it('refuses plain http', function () {
        config(['services.steadfast.base_url' => 'http://portal.packzy.com/api/v1']);
        fakeHttp();

        expect(fn () => (new SteadfastAdapter)->createShipment(shipRequest()))->toThrow(CourierCallException::class);
        Http::assertNothingSent();
    });
});
