<?php

use App\Enums\MetaEventStatus;
use App\Enums\OrderStatus as O;
use App\Enums\PaymentMethod as M;
use App\Enums\PaymentStatus as P;
use App\Events\OrderConfirmed;
use App\Models\Customer;
use App\Models\MetaEventLog;
use App\Models\OrderItem;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Tests\Support\MetaHelpers;
use Tests\Support\OrderStateHelpers;

/*
| Spec 18 tests 1 to 3, 5 to 6, 9 to 14 and acceptance 3 to 11, 14, 15, 18: the Purchase event fires once, only on the
| write that sets CONFIRMED, with the stored discounted total, hashed identifiers and no prohibited field; a Meta outage
| never touches the order. The test queue runs jobs inline (QUEUE_CONNECTION=sync), as the cron-driven worker would.
| Ported from the legacy purchaseEvent, purchaseEventIdView and metaCapi.fanout tests.
*/

uses(RefreshDatabase::class, OrderStateHelpers::class, MetaHelpers::class);

beforeEach(fn () => $this->metaSetup());

function confirm($test, $order): void
{
    $admin = App\Models\User::factory()->admin()->create();
    app(App\Services\Orders\OrderStateMachine::class)->transitionOrderStatus($order->id, O::CONFIRMED, App\Services\Orders\TransitionContext::user($admin, null, []));
}

function purchaseLogs()
{
    return MetaEventLog::query()->where('event_name', 'Purchase');
}

describe('timing (6.3)', function () {
    it('fires no Purchase when a payment is verified (acceptance 4)', function () {
        $this->fakeMeta();
        $this->savePixel();
        [$order] = $this->makeOrder(order: O::PENDING_CONFIRMATION, payment: P::PENDING_VERIFICATION);

        $this->machine()->transitionPaymentStatus($order->id, P::PAID_VERIFIED, $this->asAdmin());

        expect($this->metaRequests())->toBe([])->and(MetaEventLog::query()->count())->toBe(0);
    });

    it('fires exactly one Purchase when a bKash order is confirmed, with the stored total (acceptance 5)', function () {
        $this->fakeMeta();
        $this->savePixel();
        [$order, $variant] = $this->makeOrder(order: O::PENDING_CONFIRMATION, payment: P::PAID_VERIFIED, quantity: 2);

        confirm($this, $order);

        expect($this->metaRequests())->toHaveCount(1);
        $event = $this->sentEvent();
        expect($event['event_name'])->toBe('Purchase')
            ->and($event['event_id'])->toBe('purchase:'.$order->order_number)
            ->and($event['action_source'])->toBe('website')
            ->and($event['custom_data']['value'])->toBe(1060.0)
            ->and($event['custom_data']['currency'])->toBe('BDT')
            ->and($event['custom_data']['content_type'])->toBe('product')
            ->and($event['custom_data']['content_ids'])->toBe([$variant->id])
            ->and($event['custom_data']['num_items'])->toBe(2)
            ->and($event['custom_data']['contents'][0]['id'])->toBe($variant->id)
            ->and($event['custom_data']['contents'][0]['quantity'])->toBe(2);
        $log = purchaseLogs()->sole();
        expect($log->status)->toBe(MetaEventStatus::SENT)->and($log->order_id)->toBe($order->id)->and((string) $log->value_amount)->toBe('1060.00');
    });

    it('fires Purchase for a COD order on the same CONFIRMED transition (acceptance 6)', function () {
        $this->fakeMeta();
        $this->savePixel();
        [$order] = $this->makeOrder(M::COD, order: O::COD_VERIFICATION_PENDING, payment: P::PENDING_COLLECTION);

        confirm($this, $order);

        expect($this->metaRequests())->toHaveCount(1)->and($this->sentEvent()['event_name'])->toBe('Purchase');
    });

    it('carries the coupon-discounted total, never the subtotal (acceptance 7)', function () {
        $this->fakeMeta();
        $this->savePixel();
        [$order] = $this->makeOrder(order: O::PENDING_CONFIRMATION, payment: P::PAID_VERIFIED, attributes: [
            'subtotal' => '1000.00', 'discount_amount' => '100.00', 'shipping_amount' => '60.00', 'total_amount' => '960.00',
        ]);

        confirm($this, $order);

        expect($this->sentEvent()['custom_data']['value'])->toBe(960.0);
    });

    it('sends nothing more when a confirmed order is cancelled or returned (acceptance 9)', function () {
        $this->fakeMeta();
        $this->savePixel();
        [$order] = $this->makeOrder(order: O::PENDING_CONFIRMATION, payment: P::PAID_VERIFIED);
        confirm($this, $order);
        expect($this->metaRequests())->toHaveCount(1);

        $this->machine()->transitionOrderStatus($order->id, O::PROCESSING, $this->asAdmin());
        $this->machine()->transitionOrderStatus($order->id, O::CANCELLED, $this->asAdmin('customer asked'));

        expect($this->metaRequests())->toHaveCount(1)->and(MetaEventLog::query()->count())->toBe(1);
    });
});

describe('exactly once (6.3, acceptance 8)', function () {
    it('blocks a second emission for the same order and pixel', function () {
        $this->fakeMeta();
        $this->savePixel();
        [$order] = $this->makeOrder(order: O::PENDING_CONFIRMATION, payment: P::PAID_VERIFIED);
        confirm($this, $order);

        // A forced duplicate event: the unique purchase_once_key loses the race and nothing is sent.
        Event::dispatch(new OrderConfirmed($order->id, $order->order_number, '1060.00'));

        expect($this->metaRequests())->toHaveCount(1)->and(purchaseLogs()->count())->toBe(1);
    });

    it('rejects a second Purchase row for the same order and pixel at the database', function () {
        [$order] = $this->makeOrder(order: O::PENDING_CONFIRMATION, payment: P::PAID_VERIFIED);
        $row = ['event_id' => 'purchase:X', 'event_name' => 'Purchase', 'order_id' => $order->id, 'pixel_id' => '111111111111111', 'channel' => 'CAPI', 'status' => 'SENT'];
        DB::table('meta_event_log')->insert($row + ['id' => (string) Illuminate\Support\Str::uuid()]);

        expect(fn () => DB::table('meta_event_log')->insert($row + ['id' => (string) Illuminate\Support\Str::uuid()]))->toThrow(QueryException::class);
        // A different pixel is a different slot.
        DB::table('meta_event_log')->insert(['pixel_id' => '222222222222222', 'id' => (string) Illuminate\Support\Str::uuid()] + $row);
        expect(purchaseLogs()->count())->toBe(2);
    });

    it('sends one Purchase to each enabled pixel, with the same event_id', function () {
        $this->fakeMeta();
        $this->savePixel('111111111111111');
        $this->savePixel('222222222222222');
        [$order] = $this->makeOrder(order: O::PENDING_CONFIRMATION, payment: P::PAID_VERIFIED);

        confirm($this, $order);

        expect($this->metaRequests())->toHaveCount(2)
            ->and(purchaseLogs()->pluck('pixel_id')->sort()->values()->all())->toBe(['111111111111111', '222222222222222'])
            ->and(collect($this->metaRequests())->map(fn ($r) => $r->data()['data'][0]['event_id'])->unique()->count())->toBe(1);
    });

    it('does not queue anything when the confirmation fails for stock', function () {
        $this->fakeMeta();
        $this->savePixel();
        [$order] = $this->makeOrder(order: O::PENDING_CONFIRMATION, payment: P::PAID_VERIFIED, quantity: 9, stock: 1);

        expect(fn () => confirm($this, $order))->toThrow(App\Exceptions\Conflict::class);

        expect($this->metaRequests())->toBe([])->and(MetaEventLog::query()->count())->toBe(0);
    });
});

describe('failure isolation (6.8, acceptance 10, 11, test 11)', function () {
    it('still confirms and takes stock when Meta answers 500, and records FAILED once', function () {
        $this->fakeMeta(Http::response('server error', 500));
        $this->savePixel();
        [$order, $variant] = $this->makeOrder(order: O::PENDING_CONFIRMATION, payment: P::PAID_VERIFIED, quantity: 3, stock: 10);

        confirm($this, $order);

        expect($this->statuses($order)['order'])->toBe('CONFIRMED')->and($this->stock($variant))->toBe(7)
            ->and(purchaseLogs()->sole()->status)->toBe(MetaEventStatus::FAILED)->and($this->metaRequests())->toHaveCount(1);
    });

    it('still confirms and takes stock when the call times out', function () {
        $this->fakeMeta(fn () => throw new ConnectionException('cURL error 28: timed out'));
        $this->savePixel();
        [$order, $variant] = $this->makeOrder(order: O::PENDING_CONFIRMATION, payment: P::PAID_VERIFIED, quantity: 3, stock: 10);

        confirm($this, $order);

        expect($this->statuses($order)['order'])->toBe('CONFIRMED')->and($this->stock($variant))->toBe(7)
            ->and(purchaseLogs()->sole()->status)->toBe(MetaEventStatus::FAILED);
    });

    it('does not retry a failed Purchase: the queued job runs once (acceptance 11)', function () {
        expect((new App\Jobs\SendMetaEvent([], []))->tries)->toBe(1);
    });

    it('confirms with no pixel configured and claims a SKIPPED Purchase slot (acceptance 17)', function () {
        $this->fakeMeta();
        [$order] = $this->makeOrder(order: O::PENDING_CONFIRMATION, payment: P::PAID_VERIFIED);

        confirm($this, $order);

        expect($this->statuses($order)['order'])->toBe('CONFIRMED')->and($this->metaRequests())->toBe([])
            ->and(purchaseLogs()->sole()->status)->toBe(MetaEventStatus::SKIPPED);
    });
});

describe('what leaves the platform (6.5, 6.6, acceptance 14, 15, 18)', function () {
    it('sends hashed identifiers only and never a Transaction ID, payment proof, token or password', function () {
        $this->fakeMeta();
        $this->savePixel();
        $customer = Customer::factory()->create(['email' => 'Buyer@Example.com']);
        [$order] = $this->makeOrder(order: O::PENDING_CONFIRMATION, payment: P::PAID_VERIFIED, attributes: [
            'customer_id' => $customer->id, 'full_name' => 'Rahim Uddin Khan', 'phone_number' => '01712345678',
            'bkash_transaction_id' => 'TXNSECRET12345', 'internal_note' => 'call him back', 'delivery_instructions' => 'gate code 4455',
        ]);

        confirm($this, $order);

        $body = $this->metaRequests()[0]->data();
        $user = $body['data'][0]['user_data'];
        expect($user['em'])->toBe(hash('sha256', 'buyer@example.com'))
            ->and($user['ph'])->toBe(hash('sha256', '8801712345678'))
            ->and($user['fn'])->toBe(hash('sha256', 'rahim'))
            ->and($user['ln'])->toBe(hash('sha256', 'uddin khan'));
        foreach (['em', 'ph', 'fn', 'ln'] as $key) {
            expect($user[$key])->toMatch('/^[0-9a-f]{64}$/');
        }

        $json = json_encode($body['data']);
        foreach (['Buyer@Example.com', '01712345678', 'Rahim', 'TXNSECRET12345', 'call him back', 'gate code', 'House 1', 'password'] as $leak) {
            expect($json)->not->toContain($leak);
        }
        // A key-set assertion, so a future field that is added fails here instead of leaking.
        expect(array_keys($body['data'][0]))->toBe(['event_name', 'event_id', 'event_time', 'action_source', 'event_source_url', 'user_data', 'custom_data'])
            ->and(array_keys($body['data'][0]['custom_data']))->toBe(['content_type', 'content_ids', 'contents', 'num_items', 'value', 'currency']);
    });

    it('gives a guest order the same payload shape as a registered customer, with no branch on account type', function () {
        $this->fakeMeta();
        $this->savePixel();
        $guest = Customer::factory()->create(['email' => null]);
        $member = Customer::factory()->create(['email' => 'member@example.com']);
        [$a] = $this->makeOrder(order: O::PENDING_CONFIRMATION, payment: P::PAID_VERIFIED, attributes: ['customer_id' => $guest->id]);
        [$b] = $this->makeOrder(order: O::PENDING_CONFIRMATION, payment: P::PAID_VERIFIED, attributes: ['customer_id' => $member->id]);

        confirm($this, $a);
        confirm($this, $b);

        $first = $this->sentEvent(0);
        $second = $this->sentEvent(1);
        expect(array_keys($first))->toBe(array_keys($second))
            ->and(array_keys($first['custom_data']))->toBe(array_keys($second['custom_data']))
            ->and(array_keys($first['user_data']))->toBe(['ph', 'fn', 'ln'])
            ->and(array_keys($second['user_data']))->toBe(['em', 'ph', 'fn', 'ln']);
    });

    it('reads the contents from the stored order lines', function () {
        $this->fakeMeta();
        $this->savePixel();
        [$order, $variant] = $this->makeOrder(order: O::PENDING_CONFIRMATION, payment: P::PAID_VERIFIED, quantity: 2);
        OrderItem::query()->where('order_id', $order->id)->update(['unit_price' => '499.50']);

        confirm($this, $order);

        expect($this->sentEvent()['custom_data']['contents'])->toBe([['id' => $variant->id, 'quantity' => 2, 'item_price' => 499.5]]);
    });
});

describe('the customer-facing Purchase id', function () {
    it('sends every enabled pixel the same event_id that the confirmation page hands to the browser Pixel (Step 24 check)', function () {
        $this->fakeMeta();
        $this->savePixel('111111111111111');
        $this->savePixel('222222222222222');
        [$order] = $this->makeOrder(order: O::PENDING_CONFIRMATION, payment: P::PAID_VERIFIED);
        $order->customer->forceFill(['phone_number' => $order->phone_number])->save();

        confirm($this, $order);

        $expected = 'purchase:'.$order->order_number;
        $serverIds = collect($this->metaRequests())->map(fn ($r) => $r->data()['data'][0]['event_id']);
        expect($serverIds)->toHaveCount(2)->and($serverIds->unique()->all())->toBe([$expected]);

        $html = $this->post('/orders/lookup', ['order_number' => $order->order_number, 'phone_number' => $order->phone_number])
            ->assertOk()->getContent();
        expect(substr_count($html, $expected))->toBeGreaterThanOrEqual(1);
    });

    it('is null until the order is confirmed, then purchase:<order number>, with the Pixel params (test 5)', function () {
        $this->fakeMeta();
        [$order] = $this->makeOrder(order: O::PENDING_CONFIRMATION, payment: P::PAID_VERIFIED);
        $service = app(App\Services\Orders\CustomerOrderService::class);
        $order->customer->forceFill(['phone_number' => $order->phone_number])->save();

        $before = $service->guestLookup($order->order_number, $order->phone_number);
        expect($before['purchaseEventId'])->toBeNull()->and($before['purchasePixel'])->toBeNull();

        confirm($this, $order);

        $after = $service->guestLookup($order->order_number, $order->phone_number);
        expect($after['purchaseEventId'])->toBe('purchase:'.$order->order_number)
            ->and($after['purchasePixel']['eventId'])->toBe('purchase:'.$order->order_number)
            ->and($after['purchasePixel']['params']['value'])->toBe(1060.0)
            ->and($after['purchasePixel']['params']['currency'])->toBe('BDT')
            ->and(array_keys($after['purchasePixel']['params']))->toBe(['content_type', 'content_ids', 'contents', 'num_items', 'value', 'currency']);
    });
});

describe('queue through the scheduler (spec 23 tests-required 16)', function () {
    it('queues the Purchase on the database queue at CONFIRMED and sends it only when one queue:work --stop-when-empty run drains it', function () {
        config(['queue.default' => 'database']);
        $this->fakeMeta();
        $this->savePixel('111111111111111');
        [$order] = $this->makeOrder(order: O::PENDING_CONFIRMATION, payment: P::PAID_VERIFIED);

        confirm($this, $order);

        expect($this->metaRequests())->toBe([])
            ->and(DB::table('jobs')->count())->toBe(1);

        Artisan::call('queue:work', ['--stop-when-empty' => true, '--tries' => 1]);

        expect($this->metaRequests())->toHaveCount(1)
            ->and(DB::table('jobs')->count())->toBe(0)
            ->and(purchaseLogs()->sole()->status)->toBe(MetaEventStatus::SENT);
    });
});
