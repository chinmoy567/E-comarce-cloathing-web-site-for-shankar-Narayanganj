<?php

use App\Enums\OrderStatus as O;
use App\Enums\PaymentMethod as M;
use App\Enums\PaymentStatus as P;
use App\Models\AuditLog;
use App\Models\Customer;
use App\Models\CustomerRiskCheck;
use App\Models\Order;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Support\OrderStateHelpers;
use Tests\Support\StaffHelpers;

/*
| Spec 16 over the real routes, middleware, service, provider adapter and database (port of the legacy customer-risk-service,
| status-gate, failure-handling, rate-limiting, guest-parity, permissions, audit-logging and security suites). The provider is
| HTTP-faked, so no outside call is ever made.
*/

uses(RefreshDatabase::class, StaffHelpers::class, OrderStateHelpers::class);

const RISK_KEY = 'TEST-ONLY-BDCOURIER-KEY-81d3c7';
const RISK_OK = ['status' => 'success', 'data' => ['summary' => ['total_parcel' => 25, 'success_parcel' => 22, 'cancelled_parcel' => 3, 'success_ratio' => 88]], 'risk_verdict' => ['level' => 'safe']];

beforeEach(function () {
    config([
        'services.bd_courier' => ['base_url' => 'https://courier.example.test/api', 'api_key' => RISK_KEY],
        'services.outbound_resolve' => ['courier.example.test' => ['203.0.113.50']],
    ]);
    Cache::flush();
    $this->admin = User::factory()->admin()->create(['must_change_password' => false]);
    $this->asStaff($this->admin);
});

function riskOrder(object $test, O $status = O::CONFIRMED, array $attributes = []): Order
{
    [$order] = (fn () => $this->makeOrder(M::COD, $status, P::PENDING_COLLECTION, attributes: $attributes))->call($test);

    return $order;
}

function riskUrl(Order $order): string
{
    return '/admin/orders/'.$order->order_number.'/risk-check';
}

/** A fresh fake each time: Laravel keeps earlier stubs and the first match wins, so a second Http::fake() would be ignored. */
function fakeRisk(array|Closure $body = RISK_OK, int $status = 200): void
{
    app()->forgetInstance(Illuminate\Http\Client\Factory::class);
    Http::clearResolvedInstance(Illuminate\Http\Client\Factory::class);
    Http::fake(['*' => $body instanceof Closure ? $body : Http::response($body, $status)]);
}

function providerCalls(): int
{
    return count(Http::recorded());
}

describe('the cache (tests 1, 2; acceptance 1, 2, 5)', function () {
    it('never calls the provider on GET or on opening the order page, and returns "never checked"', function () {
        fakeRisk();
        $order = riskOrder($this);

        $this->get('/admin/orders/'.$order->order_number)->assertOk();
        $this->getJson(riskUrl($order))->assertOk()
            ->assertJsonPath('data.available', false)->assertJsonPath('data.riskLevel', 'UNKNOWN')
            ->assertJsonPath('data.message', 'No risk check has been run for this customer yet.');
        $this->getJson(riskUrl($order))->assertOk();

        expect(providerCalls())->toBe(0);
    });

    it('POST calls the provider exactly once, stores a row and returns the mapped fields', function () {
        fakeRisk();
        $order = riskOrder($this);

        $this->postJson(riskUrl($order))->assertOk()
            ->assertJsonPath('data.available', true)->assertJsonPath('data.riskLevel', 'LOW')
            ->assertJsonPath('data.totalOrders', 25)->assertJsonPath('data.successfulOrders', 22)->assertJsonPath('data.returnedOrders', 3)
            ->assertJsonPath('data.successRatePercent', 88)->assertJsonPath('data.riskScore', null)
            ->assertJsonPath('data.phoneNumber', $order->customer->phone_number)
            ->assertJsonPath('data.checkedByUserIdentifier', $this->admin->user_identifier);

        expect(providerCalls())->toBe(1);
        $row = CustomerRiskCheck::query()->sole();
        expect($row->order_id)->toBe($order->id)->and($row->customer_id)->toBe($order->customer_id)->and($row->checked_by)->toBe($this->admin->id)
            ->and($row->provider)->toBe('BD_COURIER')->and($row->raw_result)->toEqual(RISK_OK);
    });

    it('is keyed by the customer: a check run for order A is shown for order B, with no second call', function () {
        fakeRisk();
        $a = riskOrder($this);
        $b = riskOrder($this, O::CONFIRMED, ['customer_id' => $a->customer_id]);
        $this->postJson(riskUrl($a))->assertOk();

        $this->getJson(riskUrl($b))->assertOk()->assertJsonPath('data.available', true)->assertJsonPath('data.riskLevel', 'LOW');

        expect(providerCalls())->toBe(1)->and(CustomerRiskCheck::query()->count())->toBe(1);
    });

    it('does not show one customer\'s result for another customer', function () {
        fakeRisk();
        $a = riskOrder($this);
        $other = riskOrder($this);
        $this->postJson(riskUrl($a))->assertOk();

        $this->getJson(riskUrl($other))->assertJsonPath('data.available', false);
    });

    it('appends a row per explicit check and GET returns the newest', function () {
        fakeRisk();
        $order = riskOrder($this);
        $this->postJson(riskUrl($order))->assertOk();
        fakeRisk(['status' => 'success', 'data' => ['summary' => ['total_parcel' => 4, 'success_parcel' => 1, 'cancelled_parcel' => 3]], 'risk_verdict' => ['level' => 'high']]);
        $this->postJson(riskUrl($order))->assertOk()->assertJsonPath('data.riskLevel', 'HIGH');

        expect(CustomerRiskCheck::query()->count())->toBe(2);
        $this->getJson(riskUrl($order))->assertJsonPath('data.riskLevel', 'HIGH')->assertJsonPath('data.successRatePercent', 25);
    });

    it('accepts the order number in any letter case', function () {
        fakeRisk();
        $order = riskOrder($this);

        $this->postJson('/admin/orders/'.strtolower($order->order_number).'/risk-check')->assertOk();
    });

    it('answers 404 for an unknown order', function () {
        $this->getJson('/admin/orders/NOPE000/risk-check')->assertNotFound();
        $this->postJson('/admin/orders/NOPE000/risk-check')->assertNotFound();
    });
});

describe('the server-side status gate (test 3; acceptance 3, 4)', function () {
    it('rejects every other status with 409 RISK_CHECK_NOT_ALLOWED, calls no provider and stores nothing', function (O $status) {
        fakeRisk();
        $order = riskOrder($this, $status);

        $this->postJson(riskUrl($order))->assertStatus(409)->assertJsonPath('error.code', 'RISK_CHECK_NOT_ALLOWED');

        expect(providerCalls())->toBe(0)->and(CustomerRiskCheck::query()->count())->toBe(0);
    })->with([O::PENDING_CONFIRMATION, O::COD_VERIFICATION_PENDING, O::CANCELLED, O::DELIVERED, O::RETURNED]);

    it('allows CONFIRMED and PROCESSING', function (O $status) {
        fakeRisk();
        $order = riskOrder($this, $status);

        $this->postJson(riskUrl($order))->assertOk()->assertJsonPath('data.canTriggerFreshCheck', true)->assertJsonPath('data.triggerBlockedReason', null);
    })->with([O::CONFIRMED, O::PROCESSING]);

    it('still shows the cached result outside the range, with a disabled trigger and the reason', function () {
        fakeRisk();
        $order = riskOrder($this);
        $this->postJson(riskUrl($order))->assertOk();
        $this->forceStatuses($order, O::DELIVERED, null);

        $this->getJson(riskUrl($order))->assertOk()->assertJsonPath('data.available', true)->assertJsonPath('data.canTriggerFreshCheck', false)
            ->assertJsonPath('data.triggerBlockedReason', 'A new check can be run while the order is Confirmed or Processing.');
    });
});

describe('failures degrade gracefully (tests 4 to 6; acceptance 8 to 10)', function () {
    it('stores CHECK_FAILED on a provider error, a timeout and a bad body, and changes no order status', function (Closure $fake) {
        fakeRisk($fake);
        $order = riskOrder($this);
        $before = $this->statuses($order);

        $this->postJson(riskUrl($order))->assertOk()
            ->assertJsonPath('data.riskLevel', 'CHECK_FAILED')->assertJsonPath('data.available', true)
            ->assertJsonPath('data.message', 'Risk check unavailable — please try again.')
            ->assertJsonPath('data.totalOrders', null);

        expect($this->statuses($order))->toBe($before)->and(CustomerRiskCheck::query()->sole()->risk_level->value)->toBe('CHECK_FAILED');
        // The failure is what the panel shows next time, not a stale success.
        $this->getJson(riskUrl($order))->assertJsonPath('data.riskLevel', 'CHECK_FAILED');
    })->with([
        '500' => [fn () => Http::response('boom', 500)],
        'timeout' => [fn () => throw new ConnectionException('cURL error 28')],
        'garbage' => [fn () => Http::response(['status' => 'weird'], 200)],
    ]);

    it('keeps the key out of what a failed check stores and returns', function () {
        fakeRisk(fn () => Http::response('boom', 500));
        $order = riskOrder($this);

        $body = $this->postJson(riskUrl($order))->getContent();

        expect($body)->not->toContain(RISK_KEY)->and(json_encode(CustomerRiskCheck::query()->sole()->raw_result))->not->toContain(RISK_KEY);
    });

    it('stores UNKNOWN for a customer with no courier history, never HIGH, with null counts', function () {
        fakeRisk(['status' => 'success', 'data' => ['summary' => ['total_parcel' => 0, 'success_parcel' => 0, 'cancelled_parcel' => 0]], 'risk_verdict' => ['level' => 'high']]);
        $order = riskOrder($this);

        $this->postJson(riskUrl($order))->assertOk()->assertJsonPath('data.riskLevel', 'UNKNOWN')
            ->assertJsonPath('data.message', 'No courier history found.')->assertJsonPath('data.totalOrders', null)->assertJsonPath('data.successRatePercent', null);
    });

    it('stores nulls for fields the provider left out and computes no success rate', function () {
        fakeRisk(['status' => 'success', 'data' => ['summary' => ['success_parcel' => 8]], 'risk_verdict' => ['level' => 'medium']]);
        $order = riskOrder($this);

        $this->postJson(riskUrl($order))->assertOk()->assertJsonPath('data.riskLevel', 'MEDIUM')
            ->assertJsonPath('data.totalOrders', null)->assertJsonPath('data.returnedOrders', null)->assertJsonPath('data.successRatePercent', null);

        $row = CustomerRiskCheck::query()->sole();
        expect($row->total_orders)->toBeNull()->and($row->returned_orders)->toBeNull()->and($row->successful_orders)->toBe(8);
    });

    it('returns 503 when the provider is not configured and does not spend the budget', function () {
        config(['services.bd_courier.api_key' => '', 'frabrilike.rate_limits.risk-check.max' => 1]);
        fakeRisk();
        $order = riskOrder($this);

        $this->postJson(riskUrl($order))->assertStatus(503)->assertJsonPath('error.code', 'RISK_PROVIDER_UNCONFIGURED')->assertJsonPath('error.message', 'Risk check is not configured.');
        $this->postJson(riskUrl($order))->assertStatus(503);
        // GET still serves the cache.
        $this->getJson(riskUrl($order))->assertOk();
        config(['services.bd_courier.api_key' => RISK_KEY]);
        $this->postJson(riskUrl($order))->assertOk();
        expect(providerCalls())->toBe(1);
    });
});

describe('what leaves and what is sent (tests 8, 9; acceptance 11, 13, 14)', function () {
    it('returns exactly the RiskCheckResponse keys and no raw or provider field', function () {
        fakeRisk();
        $order = riskOrder($this);
        $keys = ['available', 'phoneNumber', 'riskLevel', 'riskScore', 'totalOrders', 'successfulOrders', 'returnedOrders', 'successRatePercent',
            'checkedAt', 'checkedByUserIdentifier', 'canTriggerFreshCheck', 'triggerBlockedReason', 'message'];

        $post = $this->postJson(riskUrl($order))->assertOk();
        $get = $this->getJson(riskUrl($order))->assertOk();

        foreach ([$post, $get] as $response) {
            $data = $response->json('data');
            expect(array_keys($data))->toEqualCanonicalizing($keys)
                ->and($response->getContent())->not->toContain('raw_result')->not->toContain('risk_verdict')->not->toContain('total_parcel')->not->toContain(RISK_KEY);
        }
    });

    it('sends only the normalised phone: no name, address, email, order content or session', function () {
        fakeRisk();
        $order = riskOrder($this);
        $order->customer->forceFill(['full_name' => 'Rahim Uddin', 'email' => 'rahim@example.test'])->save();

        $this->postJson(riskUrl($order))->assertOk();

        Http::assertSent(function (Request $request) use ($order) {
            return $request->data() === ['phone' => $order->customer->phone_number]
                && ! str_contains($request->body(), 'Rahim') && ! str_contains($request->body(), 'rahim@example.test')
                && $request->hasHeader('Authorization', 'Bearer '.RISK_KEY) && ! $request->hasHeader('Cookie');
        });
    });

    it('never puts the provider host or key in the compiled assets or the order page', function () {
        fakeRisk();
        $order = riskOrder($this);

        $html = $this->get('/admin/orders/'.$order->order_number)->assertOk()->getContent();

        expect($html)->not->toContain('bdcourier')->not->toContain('courier.example.test')->not->toContain(RISK_KEY);
        foreach (glob(public_path('build/assets/*.js')) as $file) {
            expect(file_get_contents($file))->not->toContain('BD_COURIER')->not->toContain('bdcourier');
        }
    });
});

describe('rate limiting (test 11; acceptance 7)', function () {
    it('allows the budget, then 429 with Retry-After, per customer, and a refusal makes no provider call', function () {
        config(['frabrilike.rate_limits.risk-check.max' => 2]);
        fakeRisk();
        $a = riskOrder($this);
        $other = riskOrder($this);

        $this->postJson(riskUrl($a))->assertOk();
        $this->postJson(riskUrl($a))->assertOk();
        $this->postJson(riskUrl($a))->assertStatus(429)->assertJsonPath('error.code', 'RATE_LIMITED')->assertHeader('Retry-After');
        expect(providerCalls())->toBe(2)->and(CustomerRiskCheck::query()->where('customer_id', $a->customer_id)->count())->toBe(2);

        // A different customer is unaffected; the limit is on the customer, so a second order of customer A is refused too.
        $this->postJson(riskUrl($other))->assertOk();
        $a2 = riskOrder($this, O::CONFIRMED, ['customer_id' => $a->customer_id]);
        $this->postJson(riskUrl($a2))->assertStatus(429);
        // GET is never limited by the budget.
        $this->getJson(riskUrl($a))->assertOk();
    });

    it('does not spend the budget on an order outside the status range', function () {
        config(['frabrilike.rate_limits.risk-check.max' => 1]);
        fakeRisk();
        $blocked = riskOrder($this, O::DELIVERED);
        $ok = riskOrder($this, O::CONFIRMED, ['customer_id' => $blocked->customer_id]);

        $this->postJson(riskUrl($blocked))->assertStatus(409);
        $this->postJson(riskUrl($ok))->assertOk();
    });
});

describe('permission (test 12; acceptance 12)', function () {
    it('refuses both routes with 403 without customer.risk.check, and hides the panel', function () {
        fakeRisk();
        $order = riskOrder($this);
        $manager = User::factory()->create(['created_by' => $this->admin->id, 'must_change_password' => false]);
        // Managers hold this row by default (tier YES), so the fixture takes it away from the catalogue.
        DB::table('permissions')->where('key', 'customer.risk.check')->update(['manager_tier' => 'NO']);
        $this->forgetGuards();
        $this->asStaff($manager);

        $this->getJson(riskUrl($order))->assertForbidden();
        $this->postJson(riskUrl($order))->assertForbidden();
        $this->get('/admin/orders/'.$order->order_number)->assertOk()->assertDontSee('data-slot="customer-risk"', false);
        expect(providerCalls())->toBe(0);
    });

    it('lets a Manager use it by default (06-rbac 5.18: Yes for both)', function () {
        fakeRisk();
        $order = riskOrder($this);
        $manager = User::factory()->create(['created_by' => $this->admin->id, 'must_change_password' => false]);
        $this->forgetGuards();
        $this->asStaff($manager);

        $this->get('/admin/orders/'.$order->order_number)->assertOk()->assertSee('data-slot="customer-risk"', false);
        $this->postJson(riskUrl($order))->assertOk();
    });

    it('redirects or refuses a signed-out request', function () {
        $order = riskOrder($this);
        $this->forgetGuards();
        auth('admin')->logout();
        $this->flushSession();

        $this->getJson(riskUrl($order))->assertUnauthorized();
    });
});

describe('guest parity, audit and side effects (tests 13 to 16; acceptance 6, 15, 17, 18)', function () {
    it('behaves identically for a guest and a registered customer', function () {
        fakeRisk();
        $guest = riskOrder($this, O::CONFIRMED, ['customer_id' => Customer::factory()->create()->id]);
        $registered = riskOrder($this, O::CONFIRMED, ['customer_id' => Customer::factory()->registered()->create()->id]);

        $a = $this->postJson(riskUrl($guest))->assertOk()->json('data');
        $b = $this->postJson(riskUrl($registered))->assertOk()->json('data');

        unset($a['phoneNumber'], $a['checkedAt'], $b['phoneNumber'], $b['checkedAt']);
        expect($a)->toBe($b);
        $this->getJson(riskUrl($guest))->assertJsonPath('data.available', true);
    });

    it('writes one audit row per check naming actor, order and customer', function () {
        fakeRisk();
        $order = riskOrder($this);

        $this->postJson(riskUrl($order))->assertOk();

        $audit = AuditLog::query()->where('action', 'customer_risk_check')->sole();
        expect($audit->entity_type)->toBe('order')->and($audit->entity_id)->toBe($order->id)->and($audit->actor_user_id)->toBe($this->admin->id)
            ->and($audit->new_value['customerId'])->toBe($order->customer_id)->and($audit->new_value['orderNumber'])->toBe($order->order_number)
            ->and(json_encode($audit->new_value))->not->toContain(RISK_KEY);
    });

    it('audits a failed check too, and writes nothing for a refused one', function () {
        fakeRisk(fn () => Http::response('boom', 500));
        $order = riskOrder($this);
        $blocked = riskOrder($this, O::DELIVERED);

        $this->postJson(riskUrl($order))->assertOk();
        $this->postJson(riskUrl($blocked))->assertStatus(409);

        expect(AuditLog::query()->where('action', 'customer_risk_check')->count())->toBe(1);
    });

    it('changes no order, payment or shipment status and creates no shipment', function () {
        fakeRisk();
        $order = riskOrder($this);
        $before = $this->statuses($order);
        $shipments = DB::table('shipments')->count();
        $history = $this->historyCount($order);

        $this->postJson(riskUrl($order))->assertOk();

        expect($this->statuses($order))->toBe($before)->and(DB::table('shipments')->count())->toBe($shipments)->and($this->historyCount($order))->toBe($history);
    });

    it('puts no risk data in any customer-facing page', function () {
        fakeRisk();
        $user = User::factory()->customer()->create();
        $customer = Customer::query()->findOrFail($user->customer_id);
        $order = riskOrder($this, O::CONFIRMED, ['customer_id' => $customer->id]);
        $this->postJson(riskUrl($order))->assertOk();
        $this->forgetGuards();
        auth('admin')->logout();
        $this->flushSession();

        $pages = [
            $this->post('/orders/lookup', ['order_number' => $order->order_number, 'phone_number' => $customer->phone_number])->getContent(),
            $this->get('/track-order')->getContent(),
        ];
        $this->actingAs($user, 'customer');
        $pages[] = $this->get('/account/orders/'.$order->order_number)->getContent();
        $pages[] = $this->get('/account/orders')->getContent();

        foreach ($pages as $html) {
            expect(strtolower($html))->not->toContain('risk level')->not->toContain('customer risk')->not->toContain('risk_level')->not->toContain('risk-check')->not->toContain('courier history');
        }
    });
});

describe('the panel (acceptance 16, 19)', function () {
    it('renders the section with the documented wording and none of the forbidden words', function () {
        $order = riskOrder($this);

        $html = $this->get('/admin/orders/'.$order->order_number)->assertOk()->getContent();

        expect($html)->toContain('data-slot="customer-risk"')->toContain('Customer Risk')->toContain('Check Customer Risk')
            ->toContain('LOW RISK')->toContain('MEDIUM RISK')->toContain('HIGH RISK')->toContain('CHECK FAILED');

        preg_match('/<section[^>]*data-slot="customer-risk".*?<\/section>/s', $html, $section);
        foreach (['fraud', 'fraudster', 'criminal', 'blacklist', 'scam', 'suspect'] as $word) {
            expect(strtolower($section[0]))->not->toContain($word);
        }
        expect(strtolower(file_get_contents(resource_path('js/customer-risk.js'))))->not->toContain('fraud')->not->toContain('blacklist');
    });

    it('keeps the CONFIRMED/PROCESSING rule out of the page and the script', function () {
        $order = riskOrder($this);

        expect($this->get('/admin/orders/'.$order->order_number)->getContent())->not->toContain('PROCESSING\'')
            ->and(file_get_contents(resource_path('js/customer-risk.js')))->not->toContain('CONFIRMED')->not->toContain('forceRefresh');
    });

    it('does not call the check from the script on load, focus or an interval', function () {
        $js = file_get_contents(resource_path('js/customer-risk.js'));

        expect(substr_count($js, "method: 'POST'"))->toBe(1)->and($js)->not->toContain('addEventListener')->and(substr_count($js, 'this.check()'))->toBe(0);
    });
});
