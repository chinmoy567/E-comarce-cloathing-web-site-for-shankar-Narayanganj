<?php

use App\Enums\OrderStatus as O;
use App\Enums\PaymentMethod as M;
use App\Enums\PaymentStatus as P;
use App\Models\AuditLog;
use App\Models\Customer;
use App\Models\CustomerRiskCheck;
use App\Models\Order;
use App\Models\User;
use App\Services\Auth\PermissionService;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Tests\Support\OrderStateHelpers;
use Tests\Support\StaffHelpers;

/*
| Spec 16, step 24 port of the legacy risk-check API cases that had no Pest twin: permissions in depth (401 on both verbs,
| customer-guard session, the ASSIGNED tier, permission before lookup, CSRF), the audit trail (per check, per actor, exact
| payload, atomicity), the server status gate per status on GET, guest parity per account type, both rate limiters, and
| what a stored failure, an unknown result and the raw payload do (09-fraud-risk-check 7.2 to 7.11; 06-rbac 5.18).
| Real routes, middleware, service and MySQL; the provider is HTTP-faked.
*/

uses(RefreshDatabase::class, StaffHelpers::class, OrderStateHelpers::class);

const PORT_KEY = 'TEST-ONLY-BDCOURIER-KEY-81d3c7';
const PORT_OK = ['status' => 'success', 'data' => ['summary' => ['total_parcel' => 25, 'success_parcel' => 22, 'cancelled_parcel' => 3, 'success_ratio' => 88]], 'risk_verdict' => ['level' => 'safe']];

beforeEach(function () {
    config([
        'services.bd_courier' => ['base_url' => 'https://courier.example.test/api', 'api_key' => PORT_KEY],
        'services.outbound_resolve' => ['courier.example.test' => ['203.0.113.50']],
    ]);
    Cache::flush();
    $this->admin = User::factory()->admin()->create(['must_change_password' => false]);
    $this->asStaff($this->admin);
});

function portOrder(object $test, O $status = O::CONFIRMED, array $attributes = []): Order
{
    [$order] = (fn () => $this->makeOrder(M::COD, $status, P::PENDING_COLLECTION, attributes: $attributes))->call($test);

    return $order;
}

function portUrl(Order|string $order): string
{
    return '/admin/orders/'.($order instanceof Order ? $order->order_number : $order).'/risk-check';
}

function portFake(array|Closure $body = PORT_OK, int $status = 200): void
{
    app()->forgetInstance(Factory::class);
    Http::clearResolvedInstance(Factory::class);
    Http::fake(['*' => $body instanceof Closure ? $body : Http::response($body, $status)]);
}

function portCalls(): int
{
    return count(Http::recorded());
}

function portManager(object $test): User
{
    $manager = User::factory()->create(['created_by' => $test->admin->id, 'must_change_password' => false]);
    (fn () => $this->forgetGuards())->call($test);
    (fn () => $this->asStaff($manager))->call($test);

    return $manager;
}

function portAuditRows(Order $order)
{
    return AuditLog::query()->where('action', 'customer_risk_check')->where('entity_id', $order->id)->get();
}

class EnforcedRiskCsrf extends ValidateCsrfToken
{
    protected function runningUnitTests()
    {
        return false;
    }
}

describe('permissions in depth (06 5.18; spec 16 test 12, acceptance 12)', function () {
    it('answers 401 to both verbs without a session, and calls no provider', function () {
        portFake();
        $order = portOrder($this);
        $this->forgetGuards();
        auth('admin')->logout();
        $this->flushSession();

        $this->getJson(portUrl($order))->assertUnauthorized();
        $this->postJson(portUrl($order))->assertUnauthorized();

        expect(portCalls())->toBe(0);
    });

    it('does not treat a customer-guard session as staff: 401 on both verbs', function () {
        portFake();
        $order = portOrder($this);
        $user = User::factory()->customer()->create();
        $this->forgetGuards();
        auth('admin')->logout();
        $this->flushSession();
        $this->actingAs($user, 'customer');

        $this->getJson(portUrl($order))->assertUnauthorized();
        $this->postJson(portUrl($order))->assertUnauthorized();

        expect(portCalls())->toBe(0)->and(CustomerRiskCheck::query()->count())->toBe(0);
    });

    it('is Yes for Admin and Yes for Manager in the seeded matrix (5.18 transcribed)', function () {
        $row = DB::table('permissions')->where('key', 'customer.risk.check')->first();

        expect([$row->admin_tier, $row->manager_tier])->toBe(['YES', 'YES']);
    });

    it('refuses POST to an unpermitted Manager with 403 FORBIDDEN: no call, no row, no audit row, order untouched', function () {
        portFake();
        $order = portOrder($this);
        $before = $this->statuses($order);
        DB::table('permissions')->where('key', 'customer.risk.check')->update(['manager_tier' => 'NO']);
        portManager($this);

        $this->postJson(portUrl($order))->assertForbidden()->assertJsonPath('error.code', 'FORBIDDEN');

        expect(portCalls())->toBe(0)->and(CustomerRiskCheck::query()->count())->toBe(0)->and(portAuditRows($order))->toHaveCount(0)
            ->and($this->statuses($order))->toBe($before);
    });

    it('works as an ASSIGNED key: 403 ungranted, 200 on both verbs once granted, 403 again once revoked, Admin unaffected', function () {
        portFake();
        $order = portOrder($this);
        DB::table('permissions')->where('key', 'customer.risk.check')->update(['manager_tier' => 'ASSIGNED']);
        $manager = portManager($this);

        $this->getJson(portUrl($order))->assertForbidden();

        app(PermissionService::class)->grant($manager->id, 'customer.risk.check', $this->admin->id);
        $this->getJson(portUrl($order))->assertOk();
        $this->postJson(portUrl($order))->assertOk();

        app(PermissionService::class)->revoke($manager->id, 'customer.risk.check');
        $this->getJson(portUrl($order))->assertForbidden();

        (fn () => $this->forgetGuards())->call($this);
        $this->asStaff($this->admin);
        $this->getJson(portUrl($order))->assertOk();
    });

    it('checks permission before it looks the order up: an unknown number is 403, not 404, for an unpermitted Manager', function () {
        DB::table('permissions')->where('key', 'customer.risk.check')->update(['manager_tier' => 'NO']);
        portManager($this);

        $this->getJson(portUrl('FBK-20261002-ZZZZZZ'))->assertForbidden()->assertJsonPath('error.code', 'FORBIDDEN');
    });

    it('rejects a POST without a CSRF token with 419, not as a permission result, and calls nothing', function () {
        portFake();
        $order = portOrder($this);
        $this->app->bind(ValidateCsrfToken::class, EnforcedRiskCsrf::class);

        $this->post(portUrl($order))->assertStatus(419);

        expect(portCalls())->toBe(0)->and(CustomerRiskCheck::query()->count())->toBe(0);
    });
});

describe('the audit trail (5.15 rule 10; spec 16 test 14, acceptance 15)', function () {
    it('records the acting Manager, not the Admin', function () {
        portFake();
        $order = portOrder($this);
        $manager = portManager($this);

        $this->postJson(portUrl($order))->assertOk();

        $rows = portAuditRows($order);
        expect($rows)->toHaveCount(1)->and($rows[0]->actor_user_id)->toBe($manager->id);
    });

    it('appends one audit row per explicit check: three checks, three rows', function () {
        portFake();
        $order = portOrder($this);

        foreach (range(1, 3) as $_) {
            $this->postJson(portUrl($order))->assertOk();
        }

        expect(portAuditRows($order))->toHaveCount(3);
    });

    it('writes no audit row for a GET or a gated 409', function () {
        portFake();
        $ok = portOrder($this);
        $gated = portOrder($this, O::CANCELLED);

        $this->getJson(portUrl($ok))->assertOk();
        $this->postJson(portUrl($gated))->assertStatus(409);

        expect(portAuditRows($ok))->toHaveCount(0)->and(portAuditRows($gated))->toHaveCount(0);
    });

    it('carries exactly orderNumber, customerId, riskLevel and riskCheckId: no phone, no provider data', function () {
        portFake();
        $order = portOrder($this);

        $this->postJson(portUrl($order))->assertOk();

        $row = portAuditRows($order)->sole();
        expect(array_keys($row->new_value))->toEqualCanonicalizing(['orderNumber', 'customerId', 'riskLevel', 'riskCheckId'])
            ->and($row->new_value['riskCheckId'])->toBe(CustomerRiskCheck::query()->sole()->id)
            ->and($row->actor_type->value)->toBe('USER')
            ->and(json_encode($row))->not->toContain($order->customer->phone_number)->not->toContain('risk_verdict');
    });

    it('rolls the risk row back when its audit row cannot be written: no unaudited check', function () {
        portFake();
        $order = portOrder($this);
        $event = 'eloquent.creating: '.AuditLog::class;
        Event::listen($event, fn () => throw new RuntimeException('injected audit failure'));

        try {
            $this->postJson(portUrl($order))->assertStatus(500);
            expect(CustomerRiskCheck::query()->count())->toBe(0)->and(portAuditRows($order))->toHaveCount(0);
        } finally {
            Event::forget($event);
        }

        $this->postJson(portUrl($order))->assertOk();
        expect(CustomerRiskCheck::query()->count())->toBe(1)->and(portAuditRows($order))->toHaveCount(1);
    });
});

describe('server authority and cache (7.6, 7.9; spec 16 tests 1, 10, 15)', function () {
    it('ignores a client-supplied riskLevel, counts, phone, customer id or force flag: the stored and sent values are the server\'s', function () {
        portFake();
        $order = portOrder($this);
        $other = Customer::factory()->create();

        $response = $this->postJson(portUrl($order), [
            'riskLevel' => 'HIGH', 'totalOrders' => 999, 'successfulOrders' => 0, 'phone' => '01999999999', 'phoneNumber' => '01999999999',
            'customerId' => $other->id, 'forceRefresh' => true,
        ])->assertOk();

        expect($response->json('data.riskLevel'))->toBe('LOW')->and($response->json('data.totalOrders'))->toBe(25)
            ->and($response->json('data.phoneNumber'))->toBe($order->customer->phone_number)
            ->and(CustomerRiskCheck::query()->where('customer_id', $other->id)->count())->toBe(0);
        Http::assertSent(fn ($r) => $r->data() === ['phone' => $order->customer->phone_number]);
    });

    it('serves GET after POST from the stored row with no second provider call', function () {
        portFake();
        $order = portOrder($this);
        $this->postJson(portUrl($order))->assertOk();

        $this->getJson(portUrl($order))->assertOk()->assertJsonPath('data.riskLevel', 'LOW')->assertJsonPath('data.totalOrders', 25);

        expect(portCalls())->toBe(1);
    });

    it('stores no success-rate column: the rate is derived for display only (7.5)', function () {
        $columns = Schema::getColumnListing('customer_risk_checks');

        expect(collect($columns)->filter(fn ($c) => str_contains($c, 'rate') || str_contains($c, 'ratio') || str_contains($c, 'percent'))->all())->toBe([]);
    });

    it('leaves order, payment, shipment, history and shipments alone even when the result is HIGH (7.8 advisory only)', function () {
        portFake(['status' => 'success', 'data' => ['summary' => ['total_parcel' => 10, 'success_parcel' => 1, 'cancelled_parcel' => 9]], 'risk_verdict' => ['level' => 'high']]);
        $order = portOrder($this, O::PROCESSING);
        $before = $this->statuses($order);
        $history = $this->historyCount($order);
        $shipments = DB::table('shipments')->count();

        $this->postJson(portUrl($order))->assertOk()->assertJsonPath('data.riskLevel', 'HIGH');
        $this->getJson(portUrl($order))->assertOk();

        expect($this->statuses($order))->toBe($before)->and($this->historyCount($order))->toBe($history)->and(DB::table('shipments')->count())->toBe($shipments);
    });
});

describe('failures and results that are not a clean answer (7.8; spec 16 tests 4 to 6)', function () {
    it('returns a stored failure from GET as available with the same message, not "never checked"', function () {
        portFake(fn () => Http::response('boom', 500));
        $order = portOrder($this);
        $this->postJson(portUrl($order))->assertOk();

        $this->getJson(portUrl($order))->assertOk()->assertJsonPath('data.available', true)->assertJsonPath('data.riskLevel', 'CHECK_FAILED')
            ->assertJsonPath('data.message', 'Risk check unavailable — please try again.');
    });

    it('replaces a stale failure with a later success', function () {
        portFake(fn () => Http::response('boom', 500));
        $order = portOrder($this);
        $this->postJson(portUrl($order))->assertOk()->assertJsonPath('data.riskLevel', 'CHECK_FAILED');
        portFake();

        $this->postJson(portUrl($order))->assertOk()->assertJsonPath('data.riskLevel', 'LOW');

        $this->getJson(portUrl($order))->assertJsonPath('data.riskLevel', 'LOW')->assertJsonPath('data.message', null);
        expect(CustomerRiskCheck::query()->count())->toBe(2);
    });

    it('keeps the order fully operable after a failed check', function () {
        portFake(fn () => Http::response('boom', 500));
        $order = portOrder($this);
        $this->postJson(portUrl($order))->assertOk();

        $this->postJson('/admin/orders/'.$order->order_number.'/cancel', ['reason' => 'customer asked to cancel'])->assertOk();

        expect($this->statuses($order)['order'])->toBe('CANCELLED');
    });

    it('does not call an UNKNOWN result that carries counts "no history", and never makes it HIGH', function () {
        portFake(['status' => 'success', 'data' => ['summary' => ['total_parcel' => 6, 'success_parcel' => 5, 'cancelled_parcel' => 1]], 'risk_verdict' => ['level' => 'mystery']]);
        $order = portOrder($this);

        $this->postJson(portUrl($order))->assertOk()->assertJsonPath('data.riskLevel', 'UNKNOWN')->assertJsonPath('data.totalOrders', 6)
            ->assertJsonPath('data.message', 'A risk level could not be determined from the courier data.');
    });

    it('stores the raw provider payload for audit and returns none of it', function () {
        $marker = 'SYNTHETIC-PROVIDER-ONLY-MARKER';
        portFake(PORT_OK + ['syntheticProviderOnly' => $marker]);
        $order = portOrder($this);

        $post = $this->postJson(portUrl($order))->assertOk();
        $get = $this->getJson(portUrl($order))->assertOk();

        expect(json_encode(CustomerRiskCheck::query()->sole()->raw_result))->toContain($marker);
        foreach ([$post, $get] as $response) {
            expect($response->getContent())->not->toContain($marker)->not->toContain('syntheticProviderOnly')->not->toContain('raw')->not->toContain('BD_COURIER');
        }
    });

    it('keeps the full key set for a never-checked, a no-history and a failed result alike', function () {
        $keys = ['available', 'phoneNumber', 'riskLevel', 'riskScore', 'totalOrders', 'successfulOrders', 'returnedOrders', 'successRatePercent',
            'checkedAt', 'checkedByUserIdentifier', 'canTriggerFreshCheck', 'triggerBlockedReason', 'message'];
        $never = portOrder($this);
        $this->getJson(portUrl($never))->assertOk();
        expect(array_keys($this->getJson(portUrl($never))->json('data')))->toEqualCanonicalizing($keys);

        portFake(['status' => 'success', 'data' => ['summary' => ['total_parcel' => 0]], 'risk_verdict' => ['level' => 'safe']]);
        $noHistory = portOrder($this);
        $none = $this->postJson(portUrl($noHistory))->assertOk();
        expect(array_keys($none->json('data')))->toEqualCanonicalizing($keys)->and($none->json('data.message'))->toBe('No courier history found.');

        portFake(['oops' => PORT_KEY], 500);
        $failed = portOrder($this);
        $bad = $this->postJson(portUrl($failed))->assertOk();
        expect(array_keys($bad->json('data')))->toEqualCanonicalizing($keys)->and($bad->json('data.riskLevel'))->toBe('CHECK_FAILED')->and($bad->getContent())->not->toContain(PORT_KEY);
    });

    it('answers a gated 409 and a missing 404 with plain error envelopes carrying no raw payload', function () {
        portFake();
        $cancelled = portOrder($this, O::CANCELLED);

        $conflict = $this->postJson(portUrl($cancelled))->assertStatus(409);
        $missing = $this->postJson(portUrl('NOPE000'))->assertNotFound();

        expect($conflict->json('error.code'))->toBe('RISK_CHECK_NOT_ALLOWED');
        foreach ([$conflict, $missing] as $response) {
            expect($response->getContent())->not->toContain('raw_result')->not->toContain('BD_COURIER')->not->toContain('summary');
        }
    });

    it('keeps the key out of every response, stored row and audit row for each outcome: :dataset', function (Closure $reply) {
        portFake($reply);
        $order = portOrder($this);

        $post = $this->postJson(portUrl($order))->getContent();
        $get = $this->getJson(portUrl($order))->getContent();

        $stored = json_encode([DB::table('customer_risk_checks')->get(), DB::table('audit_logs')->where('entity_id', $order->id)->get()]);
        foreach ([$post, $get, $stored] as $blob) {
            expect($blob)->not->toContain(PORT_KEY);
        }
    })->with([
        'success' => [fn () => Http::response(PORT_OK)],
        'a 500 echoing the key' => [fn () => Http::response(['error' => 'bad key '.PORT_KEY], 500)],
        'a network error naming the key' => [fn () => throw new ConnectionException('connect failed Bearer '.PORT_KEY)],
    ]);
});

describe('the server status gate on GET (7.2; spec 16 test 3, acceptance 3, 4)', function () {
    it('reports the gate for a :dataset order and never calls the provider', function (O $status, bool $allowed) {
        portFake();
        $order = portOrder($this, $status);

        $response = $this->getJson(portUrl($order))->assertOk();

        expect($response->json('data.canTriggerFreshCheck'))->toBe($allowed)
            ->and($response->json('data.triggerBlockedReason'))->toBe($allowed ? null : 'A new check can be run while the order is Confirmed or Processing.')
            ->and(portCalls())->toBe(0);
    })->with([
        'CONFIRMED' => [O::CONFIRMED, true],
        'PROCESSING' => [O::PROCESSING, true],
        'PENDING_CONFIRMATION' => [O::PENDING_CONFIRMATION, false],
        'COD_VERIFICATION_PENDING' => [O::COD_VERIFICATION_PENDING, false],
        'CANCELLED' => [O::CANCELLED, false],
        'DELIVERED' => [O::DELIVERED, false],
        'RETURNED' => [O::RETURNED, false],
    ]);

    it('reads the current status: refused while PENDING_CONFIRMATION, allowed once CONFIRMED', function () {
        portFake();
        $order = portOrder($this, O::PENDING_CONFIRMATION);

        $this->postJson(portUrl($order))->assertStatus(409);
        $this->forceStatuses($order, O::CONFIRMED, null);
        $this->postJson(portUrl($order))->assertOk();

        expect(portCalls())->toBe(1);
    });

    it('gates a Manager exactly like an Admin', function () {
        portFake();
        $order = portOrder($this, O::CANCELLED);
        portManager($this);

        $this->postJson(portUrl($order))->assertStatus(409)->assertJsonPath('error.code', 'RISK_CHECK_NOT_ALLOWED');
    });

    it('answers a malformed order number with 404 and no provider call, never a query error', function () {
        portFake();

        $this->getJson(portUrl('x'))->assertNotFound();
        $this->postJson(portUrl(rawurlencode("FBK-1'; DROP TABLE orders;--")))->assertNotFound();

        expect(portCalls())->toBe(0)->and(Schema::hasTable('orders'))->toBeTrue();
    });
});

describe('guest parity (2.9.8, 7.6; spec 16 test 13, acceptance 6)', function () {
    it('runs GET, POST, GET the same way for a :dataset customer, with one call and one stored row', function (bool $registered) {
        portFake();
        $customer = $registered ? Customer::factory()->registered()->create() : Customer::factory()->create();
        $order = portOrder($this, O::CONFIRMED, ['customer_id' => $customer->id]);

        $this->getJson(portUrl($order))->assertOk()->assertJsonPath('data.available', false)->assertJsonPath('data.riskLevel', 'UNKNOWN');
        $this->postJson(portUrl($order))->assertOk()->assertJsonPath('data.riskLevel', 'LOW');
        $this->getJson(portUrl($order))->assertOk()->assertJsonPath('data.available', true);

        expect(portCalls())->toBe(1)->and(CustomerRiskCheck::query()->where('customer_id', $customer->id)->count())->toBe(1);
    })->with(['guest' => [false], 'registered' => [true]]);

    it('treats the failure and no-history paths the same for a :dataset customer', function (bool $registered) {
        $customer = $registered ? Customer::factory()->registered()->create() : Customer::factory()->create();
        $order = portOrder($this, O::CONFIRMED, ['customer_id' => $customer->id]);

        portFake(fn () => Http::response('boom', 500));
        $this->postJson(portUrl($order))->assertOk()->assertJsonPath('data.riskLevel', 'CHECK_FAILED');
        portFake(['status' => 'success', 'data' => ['summary' => ['total_parcel' => 0]], 'risk_verdict' => ['level' => 'high']]);
        $this->postJson(portUrl($order))->assertOk()->assertJsonPath('data.riskLevel', 'UNKNOWN')->assertJsonPath('data.message', 'No courier history found.');
    })->with(['guest' => [false], 'registered' => [true]]);

    it('keeps the cached result when a guest later registers on the same customer record', function () {
        portFake();
        $customer = Customer::factory()->create();
        $order = portOrder($this, O::CONFIRMED, ['customer_id' => $customer->id]);
        $this->postJson(portUrl($order))->assertOk();

        DB::table('customers')->where('id', $customer->id)->update(['account_type' => 'REGISTERED']);

        $this->getJson(portUrl($order))->assertOk()->assertJsonPath('data.available', true)->assertJsonPath('data.riskLevel', 'LOW');
        expect(portCalls())->toBe(1);
    });

    it('has no branch on the account type anywhere in the risk code', function () {
        foreach (glob(app_path('Services/Fraud/{,Providers/}*.php'), GLOB_BRACE) as $file) {
            expect(file_get_contents($file))->not->toMatch('/account_type|AccountType|isGuest|->registered/i');
        }
        expect(file_get_contents(app_path('Http/Controllers/Admin/RiskCheckController.php')))->not->toMatch('/account_type|AccountType/i');
    });

    it('keeps the risk code and the courier shipment code in separate modules (7.3)', function () {
        foreach (glob(app_path('Services/Fraud/{,Providers/}*.php'), GLOB_BRACE) as $file) {
            expect(file_get_contents($file))->not->toContain('Services\\Courier');
        }
        foreach (glob(app_path('Services/Courier/{,Adapters/}*.php'), GLOB_BRACE) as $file) {
            expect(file_get_contents($file))->not->toContain('Services\\Fraud');
        }
    });
});

describe('the two limiters (11.3; spec 16 test 11, acceptance 7)', function () {
    it('refuses a different actor on a different address for the same customer, with the per-customer message', function () {
        config(['frabrilike.rate_limits.risk-check.max' => 3]);
        portFake();
        $order = portOrder($this);
        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.10']);
        foreach (range(1, 3) as $_) {
            $this->postJson(portUrl($order))->assertOk();
        }

        portManager($this);
        $response = $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.20'])->postJson(portUrl($order))->assertStatus(429);

        expect($response->json('error.code'))->toBe('RATE_LIMITED')->and($response->json('error.message'))->toBe('Too many checks for this customer. Please try again later.')
            ->and((int) $response->headers->get('Retry-After'))->toBeGreaterThan(0)->and(portCalls())->toBe(3)->and(CustomerRiskCheck::query()->count())->toBe(3);
    });

    it('does not throttle staff together because they share one address: each actor has their own budget', function () {
        config(['frabrilike.rate_limits.risk-check.max' => 5, 'frabrilike.rate_limits.risk-check.ip_max' => 2]);
        portFake();
        $first = portOrder($this);
        $second = portOrder($this);
        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.10']);
        foreach (range(1, 2) as $_) {
            $this->postJson(portUrl($first))->assertOk();
        }

        portManager($this);
        foreach (range(1, 2) as $_) {
            $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.10'])->postJson(portUrl($second))->assertOk();
        }
        expect(portCalls())->toBe(4);
    });

    it('caps one actor across customers with the route limiter, not the customer message', function () {
        config(['frabrilike.rate_limits.risk-check.max' => 5, 'frabrilike.rate_limits.risk-check.ip_max' => 2]);
        portFake();
        $first = portOrder($this);
        $second = portOrder($this);
        foreach (range(1, 2) as $_) {
            $this->postJson(portUrl($first))->assertOk();
        }

        $response = $this->postJson(portUrl($second))->assertStatus(429);

        expect($response->json('error.message'))->not->toBe('Too many checks for this customer. Please try again later.')
            ->and(CustomerRiskCheck::query()->where('customer_id', $second->customer_id)->count())->toBe(0);
    });

    it('leaves GET readable after the budget is exhausted', function () {
        config(['frabrilike.rate_limits.risk-check.max' => 1]);
        portFake();
        $order = portOrder($this);
        $this->postJson(portUrl($order))->assertOk();
        $this->postJson(portUrl($order))->assertStatus(429);

        foreach (range(1, 5) as $_) {
            $this->getJson(portUrl($order))->assertOk()->assertJsonPath('data.available', true);
        }
        expect(portCalls())->toBe(1);
    });
});
