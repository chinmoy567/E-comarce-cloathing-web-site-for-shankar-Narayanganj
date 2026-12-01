<?php

use App\Enums\ShipmentStatus as S;
use App\Services\Courier\Adapters\PathaoAdapter;
use App\Services\Courier\Adapters\SteadfastAdapter;
use App\Services\Courier\CourierCallException;
use App\Services\Courier\Data\CourierShipmentRequest;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/*
| Spec 14, step 24 port of legacy adapter cases that had no Pest twin: Pathao name/address truncation, kg weight as a
| number, a login that fails or cannot be reached (NOT_CREATED, nothing was sent), a failed token request that is not
| cached, no webhook methods on Pathao; Steadfast webhook verification and parsing (Bearer AND HMAC, idempotency key and
| content-key fallback, partial delivery, ignored event types, malformed input) and the full official status table.
| Http::fake only; no outside call is made.
*/

uses(RefreshDatabase::class);

const PATHAO_BASE = 'https://api-hermes.pathao.com/aladdin/api/v1';

beforeEach(function () {
    config([
        'services.pathao' => ['base_url' => 'https://api-hermes.pathao.com', 'client_id' => 'cid-secret', 'client_secret' => 'csecret-VALUE', 'username' => 'merchant@example.test', 'password' => 'pw-VALUE', 'store_id' => '12345'],
        'services.steadfast' => ['base_url' => 'https://portal.packzy.com/api/v1', 'api_key' => 'sf-key-VALUE', 'secret_key' => 'sf-secret-VALUE', 'webhook_token' => 'wh-token-VALUE'],
        'services.outbound_resolve' => ['api-hermes.pathao.com' => ['203.0.113.10'], 'portal.packzy.com' => ['203.0.113.11']],
    ]);
    Cache::flush();
});

function edgeFake(array $stubs = []): void
{
    app()->forgetInstance(Factory::class);
    Http::clearResolvedInstance(Factory::class);
    Http::fake($stubs);
}

function edgeRequest(array $over = []): CourierShipmentRequest
{
    return new CourierShipmentRequest(...array_merge([
        'orderReference' => 'AB1234',
        'recipient' => ['name' => 'Rahim Uddin', 'phone' => '+8801712345678', 'division' => 'Dhaka', 'district' => 'Dhaka', 'area_unit_type' => 'THANA',
            'area_unit_name' => 'Gulshan', 'ward_unit_type' => 'WARD', 'ward_unit_name' => 'Ward 19', 'detailed_address' => 'House 1, Road 2', 'postal_code' => '1212'],
        'items' => [['name' => 'Cotton Shirt', 'quantity' => 2]],
        'orderAmount' => '1060.00',
        'codAmount' => '1060.00',
        'weightGrams' => 800,
        'deliveryInstructions' => null,
    ], $over));
}

describe('Pathao order body limits (Merchant API create-order)', function () {
    it('truncates a recipient name longer than 100 characters', function () {
        $body = (new PathaoAdapter)->orderBody(edgeRequest(['recipient' => array_merge(edgeRequest()->recipient, ['name' => str_repeat('N', 150)])]), 1);

        expect(mb_strlen($body['recipient_name']))->toBe(100);
    });

    it('truncates an address longer than 220 characters and still sends at least 10', function () {
        $body = (new PathaoAdapter)->orderBody(edgeRequest(['recipient' => array_merge(edgeRequest()->recipient, ['detailed_address' => str_repeat('Road ', 80)])]), 1);

        expect(mb_strlen($body['recipient_address']))->toBeLessThanOrEqual(220)->toBeGreaterThanOrEqual(10);
    });

    it('sends item_weight as a float in kg: :dataset grams', function (int $grams, float $kg) {
        $weight = (new PathaoAdapter)->orderBody(edgeRequest(['weightGrams' => $grams]), 1)['item_weight'];

        expect($weight)->toBeFloat()->toBe($kg);
    })->with([
        '0' => [0, 0.5], '1' => [1, 0.5], '499' => [499, 0.5], '500' => [500, 0.5], '1234' => [1234, 1.234], '10000' => [10_000, 10.0], '99999' => [99_999, 10.0],
    ]);

    it('rounds COD to whole taka, and never sends a negative amount', function () {
        expect((new PathaoAdapter)->orderBody(edgeRequest(['codAmount' => '1499.50']), 1)['amount_to_collect'])->toBe(1500)
            ->and((new PathaoAdapter)->orderBody(edgeRequest(['codAmount' => '-5']), 1)['amount_to_collect'])->toBe(0);
    });

    it('posts to the single-order endpoint, never the bulk one', function () {
        edgeFake([
            PATHAO_BASE.'/issue-token' => Http::response(['access_token' => 'tok-1', 'expires_in' => 3600]),
            PATHAO_BASE.'/orders' => Http::response(['data' => ['consignment_id' => 'PCN1']]),
        ]);

        (new PathaoAdapter)->createShipment(edgeRequest());

        Http::assertSent(fn ($r) => $r->url() === PATHAO_BASE.'/orders');
        Http::assertNotSent(fn ($r) => str_contains($r->url(), 'bulk'));
    });

    it('has no webhook methods', function () {
        expect(method_exists(PathaoAdapter::class, 'verifyWebhook'))->toBeFalse()->and(method_exists(PathaoAdapter::class, 'parseWebhook'))->toBeFalse();
    });
});

describe('Pathao login failures happen before any order is sent', function () {
    it('classifies an unreachable login as NOT_CREATED with a generic message', function () {
        edgeFake([PATHAO_BASE.'/issue-token' => fn () => throw new ConnectionException('timeout'), PATHAO_BASE.'/orders' => Http::response([])]);

        try {
            (new PathaoAdapter)->createShipment(edgeRequest());
            $this->fail('Expected a failure');
        } catch (CourierCallException $e) {
            expect($e->outcome)->toBe(CourierCallException::NOT_CREATED)->and($e->getMessage())->toBe('Pathao could not be reached.');
        }
        Http::assertNotSent(fn ($r) => str_ends_with($r->url(), '/orders'));
    });

    it('does not cache a failed token request: the next call asks again', function () {
        edgeFake([PATHAO_BASE.'/issue-token' => Http::sequence()->push(['message' => 'down'], 500)->push(['access_token' => 'tok-2', 'expires_in' => 3600]),
            PATHAO_BASE.'/orders' => Http::response(['data' => ['consignment_id' => 'PCN2']])]);
        $adapter = new PathaoAdapter;

        expect(fn () => $adapter->createShipment(edgeRequest()))->toThrow(CourierCallException::class);
        expect(Cache::get('courier:pathao:token'))->toBeNull();

        expect($adapter->createShipment(edgeRequest())->courierOrderId)->toBe('PCN2');
    });
});

describe('Steadfast webhook verification (Bearer token AND HMAC signature)', function () {
    function steadfastBody(): string
    {
        return json_encode(['notification_type' => 'delivery_status', 'consignment_id' => 12345, 'invoice' => 'INV-67890', 'cod_amount' => 1500.0, 'status' => 'delivered',
            'delivery_charge' => 100.0, 'tracking_message' => 'Your package has been delivered successfully.', 'updated_at' => '2025-03-02 12:45:30']);
    }

    function steadfastHeaders(?string $body = null, string $token = 'wh-token-VALUE'): array
    {
        return ['authorization' => 'Bearer wh-token-VALUE', 'x-signature' => hash_hmac('sha256', $body ?? steadfastBody(), $token), 'idempotency-key' => 'idem-1'];
    }

    it('accepts a matching Bearer token and signature', function () {
        expect((new SteadfastAdapter)->verifyWebhook(steadfastBody(), steadfastHeaders()))->toBeTrue();
    });

    it('rejects :dataset', function (string $why) {
        $headers = steadfastHeaders();
        $body = steadfastBody();
        match ($why) {
            'a wrong Bearer token' => $headers['authorization'] = 'Bearer wrong',
            'a signature made with another token' => $headers['x-signature'] = hash_hmac('sha256', $body, 'other-token'),
            'a body changed after signing' => $body .= ' ',
            'a missing Authorization header' => $headers = ['x-signature' => $headers['x-signature']],
            'a missing signature' => $headers = ['authorization' => 'Bearer wh-token-VALUE'],
        };

        expect((new SteadfastAdapter)->verifyWebhook($body, $headers))->toBeFalse();
    })->with(['a wrong Bearer token', 'a signature made with another token', 'a body changed after signing', 'a missing Authorization header', 'a missing signature']);

    it('rejects everything when no webhook token is configured', function () {
        config(['services.steadfast.webhook_token' => null]);

        expect((new SteadfastAdapter)->verifyWebhook(steadfastBody(), steadfastHeaders()))->toBeFalse();
    });
});

describe('Steadfast webhook parsing', function () {
    it('reads delivery_status with the Idempotency-Key as event id and Dhaka time as UTC', function () {
        $updates = (new SteadfastAdapter)->parseWebhook('STEADFAST', steadfastBody(), steadfastHeaders());

        expect($updates)->toHaveCount(1)
            ->and($updates[0]->courierOrderId)->toBe('12345')->and($updates[0]->status)->toBe(S::DELIVERED)
            ->and($updates[0]->providerEventId)->toBe('idem-1')->and($updates[0]->occurredAt)->toBe('2025-03-02T06:45:30.000Z');
    });

    it('falls back to a content key when no Idempotency-Key is sent', function () {
        $updates = (new SteadfastAdapter)->parseWebhook('STEADFAST', steadfastBody(), []);

        expect($updates[0]->providerEventId)->toBe('12345|delivered|2025-03-02T06:45:30.000Z');
    });

    it('gives a partial delivery no status and an attention message', function () {
        $raw = json_encode(['notification_type' => 'delivery_status', 'consignment_id' => 9, 'status' => 'partial_delivered']);

        $update = (new SteadfastAdapter)->parseWebhook('STEADFAST', $raw, [])[0];

        expect($update->status)->toBeNull()->and($update->attention)->toContain('partial delivery');
    });

    it('ignores the %s event type', function (string $type) {
        expect((new SteadfastAdapter)->parseWebhook('STEADFAST', json_encode(['notification_type' => $type, 'consignment_id' => 1]), []))->toBe([]);
    })->with(['tracking_update', 'payment_request', 'user_update']);

    it('throws on a body that is not JSON, and on a delivery_status with no consignment id', function () {
        expect(fn () => (new SteadfastAdapter)->parseWebhook('STEADFAST', 'not json', []))->toThrow(InvalidArgumentException::class);
        expect(fn () => (new SteadfastAdapter)->parseWebhook('STEADFAST', json_encode(['notification_type' => 'delivery_status']), []))->toThrow(InvalidArgumentException::class);
    });
});

describe('Steadfast status table (official status reference)', function () {
    it('maps %s to the shared vocabulary', function (string $raw, S $status) {
        expect(SteadfastAdapter::mapStatus($raw))->toBe($status);
    })->with([
        'in_review' => ['in_review', S::CREATED],
        'pending' => ['pending', S::CREATED],
        'delivered_approval_pending' => ['delivered_approval_pending', S::OUT_FOR_DELIVERY],
        'partial_delivered_approval_pending' => ['partial_delivered_approval_pending', S::OUT_FOR_DELIVERY],
        'cancelled_approval_pending' => ['cancelled_approval_pending', S::OUT_FOR_DELIVERY],
        'unknown_approval_pending' => ['unknown_approval_pending', S::OUT_FOR_DELIVERY],
        'delivered' => ['delivered', S::DELIVERED],
        'hold' => ['hold', S::DELIVERY_FAILED],
        'cancelled' => ['cancelled', S::DELIVERY_FAILED],
        'cancelled_return_proccessing' => ['cancelled_return_proccessing', S::DELIVERY_FAILED],
        'cancelled_return_rider_assigned' => ['cancelled_return_rider_assigned', S::DELIVERY_FAILED],
        'cancelled_return_received' => ['cancelled_return_received', S::RETURNED],
    ]);

    it('sends %s to a person and never maps it to a status', function (string $raw) {
        expect(SteadfastAdapter::classifyStatus($raw))->toMatchArray(['status' => null])
            ->and(SteadfastAdapter::classifyStatus($raw)['attention'])->not->toBeNull();
        try {
            SteadfastAdapter::mapStatus($raw);
            $this->fail('Expected an unrecognized-status error');
        } catch (CourierCallException $e) {
            expect($e->unrecognizedStatus)->toBeTrue();
        }
    })->with(['partial_delivered', 'partial_delivered_return_proccessing', 'partial_delivered_return_rider_assigned', 'partial_delivered_return_received', 'exceptional', 'unknown', 'something_new']);
});
