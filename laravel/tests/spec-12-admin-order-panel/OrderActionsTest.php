<?php

use App\Enums\ActorType;
use App\Enums\OrderStatus as O;
use App\Enums\PaymentMethod as M;
use App\Enums\PaymentStatus as P;
use App\Enums\ShipmentStatus as S;
use App\Models\AuditLog;
use App\Models\Coupon;
use App\Models\Order;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use App\Services\Auth\PermissionService;
use App\Services\Orders\TransitionContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Tests\Support\OrderStateHelpers;
use Tests\Support\StaffHelpers;

/*
| Spec 13 actions over the real routes, middleware, Form Requests, AdminOrderService, OrderStateMachine and database
| (port of the legacy spec-12-admin-order-panel/adminOrderPanel.api.test.ts). Every action is one transition and leaves
| the other two statuses alone (5.21.11).
*/

uses(RefreshDatabase::class, StaffHelpers::class, OrderStateHelpers::class);

beforeEach(function () {
    $this->admin = User::factory()->admin()->create(['must_change_password' => false]);
    $this->asStaff($this->admin);
});

function panelUrl(Order $order, string $suffix = ''): string
{
    return '/admin/orders/'.$order->order_number.$suffix;
}

/** A Manager with exactly these extra grants, signed in instead of the Admin. */
function actAsManager(object $test, string ...$keys): User
{
    $manager = User::factory()->create(['created_by' => $test->admin->id, 'must_change_password' => false]);
    foreach ($keys as $key) {
        app(PermissionService::class)->grant($manager->id, $key, $test->admin->id);
    }
    (fn () => $this->forgetGuards())->call($test);
    (fn () => $this->asStaff($manager))->call($test);

    return $manager;
}

describe('each action performs its documented transition (tests 1, 2)', function () {
    it('verify moves only the payment status and then allows confirm (acceptance 4)', function () {
        [$order] = $this->makeOrder(order: O::PENDING_CONFIRMATION, payment: P::PENDING_VERIFICATION);

        $this->postJson(panelUrl($order, '/payment/verify'))->assertOk()->assertJsonPath('data.paymentStatus', 'PAID_VERIFIED');

        expect($this->statuses($order))->toBe(['order' => 'PENDING_CONFIRMATION', 'payment' => 'PAID_VERIFIED', 'shipment' => 'NOT_CREATED']);
        $this->getJson(panelUrl($order))->assertJsonPath('data.allowedActions', fn ($a) => in_array('confirm', $a, true));
    });

    it('refuses to confirm a bKash order before verification, and allows it after (acceptance 5)', function () {
        [$order] = $this->makeOrder(order: O::PENDING_CONFIRMATION, payment: P::PENDING_VERIFICATION);

        $this->postJson(panelUrl($order, '/confirm'))->assertStatus(409)->assertJsonPath('error.code', 'TRANSITION_PRECONDITION_FAILED');
        expect($this->statuses($order)['order'])->toBe('PENDING_CONFIRMATION');

        $this->postJson(panelUrl($order, '/payment/verify'))->assertOk();
        $this->postJson(panelUrl($order, '/confirm'))->assertOk()->assertJsonPath('data.orderStatus', 'CONFIRMED');
        expect($this->statuses($order))->toBe(['order' => 'CONFIRMED', 'payment' => 'PAID_VERIFIED', 'shipment' => 'NOT_CREATED']);
    });

    it('confirms a COD order without payment verification, leaving the payment pending collection (acceptance 9)', function () {
        [$order] = $this->makeOrder(M::COD, O::COD_VERIFICATION_PENDING, P::PENDING_COLLECTION);

        $this->postJson(panelUrl($order, '/cod-confirm'))->assertOk()->assertJsonPath('data.orderStatus', 'CONFIRMED');

        expect($this->statuses($order))->toBe(['order' => 'CONFIRMED', 'payment' => 'PENDING_COLLECTION', 'shipment' => 'NOT_CREATED']);
    });

    it('moves CONFIRMED to PROCESSING and touches no other status', function () {
        [$order] = $this->makeOrder(order: O::CONFIRMED, payment: P::PAID_VERIFIED);

        $this->postJson(panelUrl($order, '/processing'))->assertOk()->assertJsonPath('data.orderStatus', 'PROCESSING');

        expect($this->statuses($order))->toBe(['order' => 'PROCESSING', 'payment' => 'PAID_VERIFIED', 'shipment' => 'NOT_CREATED']);
    });
});

describe('payment rejection (acceptance 7, tests 3, 4, 11)', function () {
    it('needs a reason, stores the metadata, does not cascade and lets the customer resubmit', function () {
        [$order] = $this->makeOrder(order: O::PENDING_CONFIRMATION, payment: P::PENDING_VERIFICATION);

        $this->postJson(panelUrl($order, '/payment/reject'), [])->assertStatus(400)->assertJsonPath('error.code', 'REASON_REQUIRED');
        expect($this->statuses($order)['payment'])->toBe('PENDING_VERIFICATION');

        $this->postJson(panelUrl($order, '/payment/reject'), ['reason' => 'Amount is short by 100', 'reasonCode' => 'INCORRECT_AMOUNT'])->assertOk();

        expect($this->statuses($order))->toBe(['order' => 'PENDING_CONFIRMATION', 'payment' => 'REJECTED', 'shipment' => 'NOT_CREATED']);
        $row = DB::table('order_status_history')->where('order_id', $order->id)->where('status_field', 'payment_status')->first();
        expect($row->reason)->toBe('Amount is short by 100')->and($row->actor_user_id)->toBe($this->admin->id);
        expect(DB::table('orders')->where('id', $order->id)->value('last_payment_rejected_at'))->not->toBeNull();

        // The customer resubmits through the checkout service; the rejection stays on the record.
        $this->machine()->transitionPaymentStatus($order->id, P::PENDING_VERIFICATION, TransitionContext::customer('Customer resubmitted payment details'));
        expect($this->statuses($order)['payment'])->toBe('PENDING_VERIFICATION');
        expect(DB::table('order_status_history')->where('order_id', $order->id)->where('new_status', 'REJECTED')->count())->toBe(1);
    });

    it('rejects an unknown reason code', function () {
        [$order] = $this->makeOrder(order: O::PENDING_CONFIRMATION, payment: P::PENDING_VERIFICATION);

        $this->postJson(panelUrl($order, '/payment/reject'), ['reason' => 'x', 'reasonCode' => 'MADE_UP'])->assertStatus(400);
        expect($this->statuses($order)['payment'])->toBe('PENDING_VERIFICATION');
    });

    it('shows the rejection and the new submission in the payment trail (acceptance 8)', function () {
        [$order] = $this->makeOrder(order: O::PENDING_CONFIRMATION, payment: P::PENDING_VERIFICATION, attributes: ['bkash_transaction_id' => 'TXN111']);
        $this->postJson(panelUrl($order, '/payment/reject'), ['reason' => 'Unclear screenshot'])->assertOk();
        app(AuditLogger::class)->append([
            'entity_type' => 'order', 'entity_id' => $order->id, 'action' => 'payment_submitted',
            'previous_value' => ['transactionId' => 'TXN111'], 'new_value' => ['hasTransactionId' => true, 'hasProof' => true],
            'actor_type' => ActorType::SYSTEM,
        ]);

        $events = $this->getJson(panelUrl($order, '/payment'))->assertOk()->json('data.events');

        expect(collect($events)->pluck('kind')->all())->toContain('submitted', 'rejected')
            ->and(collect($events)->firstWhere('kind', 'rejected')['reason'])->toBe('Unclear screenshot');
    });
});

describe('method guard (acceptance 10, test 6)', function () {
    it('answers PAYMENT_METHOD_MISMATCH for a COD action on a bKash order and the reverse', function () {
        [$bkash] = $this->makeOrder(order: O::PENDING_CONFIRMATION, payment: P::PAID_VERIFIED);
        [$cod] = $this->makeOrder(M::COD, O::COD_VERIFICATION_PENDING, P::PENDING_COLLECTION);

        $this->postJson(panelUrl($bkash, '/cod-confirm'))->assertStatus(409)->assertJsonPath('error.code', 'PAYMENT_METHOD_MISMATCH');
        $this->postJson(panelUrl($cod, '/confirm'))->assertStatus(409)->assertJsonPath('error.code', 'PAYMENT_METHOD_MISMATCH');
        $this->postJson(panelUrl($cod, '/payment/verify'))->assertStatus(409)->assertJsonPath('error.code', 'PAYMENT_METHOD_MISMATCH');
    });
});

describe('stock and coupon through the panel (acceptance 6, 11, tests 7, 8)', function () {
    it('decrements on confirm, restores on cancel after confirm, and restores nothing before confirm', function () {
        [$confirmed, $variant] = $this->makeOrder(order: O::PENDING_CONFIRMATION, payment: P::PAID_VERIFIED, quantity: 2, stock: 10);

        $this->postJson(panelUrl($confirmed, '/confirm'))->assertOk();
        expect($this->stock($variant))->toBe(8);

        $this->postJson(panelUrl($confirmed, '/cancel'), ['reason' => 'Customer asked'])->assertOk();
        expect($this->stock($variant))->toBe(10);

        [$early, $other] = $this->makeOrder(order: O::PENDING_CONFIRMATION, payment: P::PENDING_VERIFICATION, quantity: 2, stock: 10);
        $this->postJson(panelUrl($early, '/cancel'), ['reason' => 'Fake order'])->assertOk();
        expect($this->stock($other))->toBe(10);
    });

    it('blocks confirmation with INSUFFICIENT_STOCK naming the variant and leaves the order unconfirmed', function () {
        [$order, $variant] = $this->makeOrder(order: O::PENDING_CONFIRMATION, payment: P::PAID_VERIFIED, quantity: 3, stock: 1);

        $response = $this->postJson(panelUrl($order, '/confirm'))->assertStatus(409)->assertJsonPath('error.code', 'INSUFFICIENT_STOCK');

        expect($response->json('error.details.0.field'))->toBe($variant->id)
            ->and($this->statuses($order)['order'])->toBe('PENDING_CONFIRMATION')
            ->and($this->stock($variant))->toBe(1);
    });

    it('leaves the coupon usage count alone on cancel (acceptance 11, section 8.27)', function () {
        $coupon = Coupon::factory()->create(['usage_count' => 3]);
        [$order] = $this->makeOrder(order: O::PENDING_CONFIRMATION, payment: P::PAID_VERIFIED, attributes: ['coupon_id' => $coupon->id, 'coupon_code' => $coupon->code]);

        $this->postJson(panelUrl($order, '/cancel'), ['reason' => 'Changed mind'])->assertOk();

        expect((int) DB::table('coupons')->where('id', $coupon->id)->value('usage_count'))->toBe(3);
    });

    it('needs a cancellation reason and records it (acceptance 11, test 11)', function () {
        [$order] = $this->makeOrder(order: O::PENDING_CONFIRMATION, payment: P::PENDING_VERIFICATION);

        $this->postJson(panelUrl($order, '/cancel'), [])->assertStatus(400)->assertJsonPath('error.code', 'REASON_REQUIRED');
        expect($this->statuses($order)['order'])->toBe('PENDING_CONFIRMATION');

        $this->postJson(panelUrl($order, '/cancel'), ['reason' => 'Out of stock'])->assertOk();
        expect(DB::table('orders')->where('id', $order->id)->value('cancellation_reason'))->toBe('Out of stock');
    });

    it('blocks cancellation when the order already has a courier parcel that cannot be cancelled (open question 6)', function () {
        [$order] = $this->makeOrder(order: O::PROCESSING, payment: P::PAID_VERIFIED, shipment: S::CREATED);

        // Spec 14 binds the real port: a parcel with no courier reference is refused, never silently cancelled.
        $this->postJson(panelUrl($order, '/cancel'), ['reason' => 'Late change'])->assertStatus(409)->assertJsonPath('error.code', 'COURIER_CANCELLATION_FAILED');
        expect($this->statuses($order)['order'])->toBe('PROCESSING');
    });
});

describe('double click (test 12)', function () {
    it('produces one confirmation, one INVALID_TRANSITION and one stock decrement', function () {
        [$order, $variant] = $this->makeOrder(order: O::PENDING_CONFIRMATION, payment: P::PAID_VERIFIED, quantity: 2, stock: 10);

        $this->postJson(panelUrl($order, '/confirm'))->assertOk();
        $this->postJson(panelUrl($order, '/confirm'))->assertStatus(409)->assertJsonPath('error.code', 'INVALID_TRANSITION');

        expect($this->stock($variant))->toBe(8);
        $this->postJson(panelUrl($order, '/payment/verify'))->assertStatus(409);
    });
});

describe('COD collection resolution (acceptance 12, 13, test 14)', function () {
    it('computes the discrepancy and clears it on resolution', function () {
        [$order] = $this->makeOrder(M::COD, O::DELIVERED, P::PENDING_COLLECTION, S::DELIVERED);

        $this->getJson(panelUrl($order))->assertJsonPath('data.hasCodCollectionDiscrepancy', true);
        expect(Schema::hasColumn('orders', 'has_cod_collection_discrepancy'))->toBeFalse();

        $this->postJson(panelUrl($order, '/payment/collection'), ['outcome' => 'COLLECTED'])->assertOk();

        expect($this->statuses($order)['payment'])->toBe('PAID_COLLECTED');
        $this->getJson(panelUrl($order))->assertJsonPath('data.hasCodCollectionDiscrepancy', false);
    });

    it('needs a reason for NOT_RECOVERABLE and leaves the order DELIVERED', function () {
        [$order] = $this->makeOrder(M::COD, O::DELIVERED, P::PENDING_COLLECTION, S::DELIVERED);

        $this->postJson(panelUrl($order, '/payment/collection'), ['outcome' => 'NOT_RECOVERABLE'])->assertStatus(400)->assertJsonPath('error.code', 'REASON_REQUIRED');
        $this->postJson(panelUrl($order, '/payment/collection'), ['outcome' => 'NOT_RECOVERABLE', 'reason' => 'Customer refused and unreachable'])->assertOk();

        expect($this->statuses($order))->toBe(['order' => 'DELIVERED', 'payment' => 'REJECTED', 'shipment' => 'DELIVERED']);
    });

    it('is refused on an order that is not delivered, and on a bKash order', function () {
        [$notDelivered] = $this->makeOrder(M::COD, O::CONFIRMED, P::PENDING_COLLECTION);
        [$bkash] = $this->makeOrder(order: O::DELIVERED, payment: P::PAID_VERIFIED);

        $this->postJson(panelUrl($notDelivered, '/payment/collection'), ['outcome' => 'COLLECTED'])->assertStatus(409);
        $this->postJson(panelUrl($bkash, '/payment/collection'), ['outcome' => 'COLLECTED'])->assertStatus(409)->assertJsonPath('error.code', 'PAYMENT_METHOD_MISMATCH');
    });
});

describe('permissions (acceptance 15, 16, tests 9, 10)', function () {
    it('answers 401 or the login page to a signed-out caller on every new endpoint', function () {
        [$order] = $this->makeOrder();
        auth('admin')->logout();
        $this->forgetGuards();

        foreach (['/payment/verify', '/payment/reject', '/confirm', '/cod-confirm', '/processing', '/cancel', '/payment/collection'] as $suffix) {
            $this->postJson(panelUrl($order, $suffix))->assertUnauthorized();
        }
        $this->getJson('/admin/orders')->assertUnauthorized();
        $this->getJson('/admin/customers')->assertUnauthorized();
        $this->getJson('/admin/dashboard/summary')->assertUnauthorized();
    });

    it('lets a default Manager verify and reject payments, view and confirm orders (the Yes rows)', function () {
        [$order] = $this->makeOrder(order: O::PENDING_CONFIRMATION, payment: P::PENDING_VERIFICATION);
        actAsManager($this);

        $this->getJson(panelUrl($order))->assertOk();
        $this->postJson(panelUrl($order, '/payment/verify'))->assertOk();
        $this->postJson(panelUrl($order, '/confirm'))->assertOk();
    });

    it('refuses cancel and processing to a Manager until order.cancel and order.update are granted', function () {
        [$order] = $this->makeOrder(order: O::CONFIRMED, payment: P::PAID_VERIFIED);
        $manager = actAsManager($this);

        $this->postJson(panelUrl($order, '/cancel'), ['reason' => 'x'])->assertForbidden();
        $this->postJson(panelUrl($order, '/processing'))->assertForbidden();
        $this->getJson(panelUrl($order))->assertJsonPath('data.allowedActions', fn ($a) => ! in_array('cancel', $a, true) && ! in_array('processing', $a, true));

        app(PermissionService::class)->grant($manager->id, 'order.cancel', $this->admin->id);
        app(PermissionService::class)->grant($manager->id, 'order.update', $this->admin->id);
        $this->forgetGuards();
        $this->asStaff($manager);

        $this->postJson(panelUrl($order, '/processing'))->assertOk();
        $this->postJson(panelUrl($order, '/cancel'), ['reason' => 'x'])->assertOk();
    });

    it('gates every route independently, with no UI involved (test 10)', function () {
        [$order] = $this->makeOrder(order: O::PENDING_CONFIRMATION, payment: P::PENDING_VERIFICATION);
        $manager = actAsManager($this);
        $revoke = fn (string $key) => app(PermissionService::class)->revoke($manager->id, $key);

        // Whatever a Manager holds by default, a key that is not held is refused.
        $permissions = app(PermissionService::class);
        $held = $permissions->effectiveKeys($manager);
        $routes = [
            'order.view' => ['get', ''], 'payment.view' => ['get', '/payment'], 'payment.verify' => ['post', '/payment/verify'],
            'payment.reject' => ['post', '/payment/reject'], 'order.confirm' => ['post', '/confirm'], 'order.cod.confirm' => ['post', '/cod-confirm'],
            'order.update' => ['post', '/processing'], 'order.cancel' => ['post', '/cancel'],
        ];
        foreach ($routes as $key => [$verb, $suffix]) {
            if (in_array($key, $held, true)) {
                continue;
            }
            $this->{$verb.'Json'}(panelUrl($order, $suffix), $verb === 'post' ? ['reason' => 'x'] : [])->assertForbidden();
        }
        expect($this->statuses($order)['order'])->toBe('PENDING_CONFIRMATION');
    });

    it('keeps the payment panel and screenshot link behind payment.view (acceptance 15)', function () {
        [$order] = $this->makeOrder(order: O::PENDING_CONFIRMATION, payment: P::PENDING_VERIFICATION);
        actAsManager($this);
        // payment.view is a Yes row for every Manager; withhold it for this request to prove the route checks it itself.
        Gate::define('payment.view', fn () => false);

        $this->getJson(panelUrl($order, '/payment'))->assertForbidden();
        $this->get(panelUrl($order, '/payment/proof'))->assertForbidden();
        $this->get(panelUrl($order))->assertOk()->assertDontSee('data-testid="payment-panel"', false);
    });
});

describe('audit completeness (acceptance 19, test 18)', function () {
    it('writes a history row and an audit row naming the actor and the reason for each action', function () {
        [$order] = $this->makeOrder(order: O::PENDING_CONFIRMATION, payment: P::PENDING_VERIFICATION);

        $this->postJson(panelUrl($order, '/payment/verify'))->assertOk();
        $this->postJson(panelUrl($order, '/confirm'))->assertOk();
        $this->postJson(panelUrl($order, '/cancel'), ['reason' => 'Customer unreachable'])->assertOk();

        expect(DB::table('order_status_history')->where('order_id', $order->id)->count())->toBe(3);
        $audit = AuditLog::query()->where('entity_id', $order->id)->where('action', 'order_status_change')->latest('created_at')->first();
        expect($audit->actor_user_id)->toBe($this->admin->id)->and($audit->reason)->toBe('Customer unreachable');
    });
});

describe('no direct status writes (acceptance 26)', function () {
    it('has no UPDATE of a status column in the panel code', function () {
        foreach ([app_path('Http/Controllers/Admin/OrderController.php'), app_path('Services/Orders/AdminOrderService.php'), app_path('Services/Customers/CustomerAdminService.php')] as $file) {
            expect(file_get_contents($file))->not->toMatch('/(order_status|payment_status|shipment_status)\s*[\'"]?\s*=>\s*[^=]/', basename($file).' writes a status');
        }
    });
});
