<?php

use App\Enums\OrderStatus as O;
use App\Enums\PaymentMethod as M;
use App\Enums\PaymentStatus as P;
use App\Enums\ShipmentStatus as S;
use App\Models\AuditLog;
use App\Models\Customer;
use App\Models\Order;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\OrderStateHelpers;
use Tests\Support\StaffHelpers;

/*
| Spec 13 list, detail, order-information edit and dashboard counters (acceptance 1 to 3, 12, 14, 17, 18, 20, 24, 25).
*/

uses(RefreshDatabase::class, StaffHelpers::class, OrderStateHelpers::class);

beforeEach(function () {
    $this->admin = User::factory()->admin()->create(['must_change_password' => false]);
    $this->asStaff($this->admin);
});

/** The order numbers shown on one list page, in order. */
function listedNumbers(object $response): array
{
    preg_match_all('/data-testid="order-row".*?font-mono[^>]*>\s*([A-Z0-9-]+)\s*</s', $response->getContent(), $m);

    return $m[1];
}

describe('order list', function () {
    it('shows three separate statuses, the guest badge and the payment method on every row (acceptance 1, 3)', function () {
        $guest = Customer::factory()->create();
        $registered = Customer::factory()->registered()->create();
        $this->makeOrder(attributes: ['customer_id' => $guest->id]);
        $this->makeOrder(M::COD, attributes: ['customer_id' => $registered->id]);

        $html = $this->get('/admin/orders')->assertOk()->getContent();

        expect(substr_count($html, 'data-testid="order-row"'))->toBe(2)
            ->and(substr_count($html, 'data-status-kind="order"'))->toBe(2)
            ->and(substr_count($html, 'data-status-kind="payment"'))->toBe(2)
            ->and(substr_count($html, 'data-status-kind="shipment"'))->toBe(2)
            ->and(substr_count($html, 'data-badge="guest"'))->toBe(1);
    });

    it('splits bKash and COD into disjoint sets that cover every order (acceptance 2)', function () {
        $this->makeOrder(M::BKASH, attributes: ['order_number' => 'AAB001']);
        $this->makeOrder(M::BKASH, attributes: ['order_number' => 'AAB002']);
        $this->makeOrder(M::COD, attributes: ['order_number' => 'AAC001']);

        $bkash = listedNumbers($this->get('/admin/orders?payment_method=BKASH'));
        $cod = listedNumbers($this->get('/admin/orders?payment_method=COD'));
        $all = listedNumbers($this->get('/admin/orders'));

        expect($bkash)->toHaveCount(2)->and($cod)->toBe(['AAC001'])
            ->and(array_intersect($bkash, $cod))->toBe([])
            ->and(collect($all)->sort()->values()->all())->toBe(collect([...$bkash, ...$cod])->sort()->values()->all());
    });

    it('filters by status, tab, guest, coupon and free text, and refuses unknown values', function () {
        $this->makeOrder(order: O::CONFIRMED, payment: P::PAID_VERIFIED, attributes: ['order_number' => 'ZZ0001', 'full_name' => 'Rahim Uddin']);
        $this->makeOrder(attributes: ['order_number' => 'ZZ0002', 'full_name' => 'Karim Mia', 'coupon_code' => 'EID10']);

        expect(listedNumbers($this->get('/admin/orders?tab=confirmed')))->toBe(['ZZ0001'])
            ->and(listedNumbers($this->get('/admin/orders?order_status[]=PENDING_CONFIRMATION')))->toBe(['ZZ0002'])
            ->and(listedNumbers($this->get('/admin/orders?q=karim')))->toBe(['ZZ0002'])
            ->and(listedNumbers($this->get('/admin/orders?q=ZZ0001')))->toBe(['ZZ0001'])
            ->and(listedNumbers($this->get('/admin/orders?has_coupon=1')))->toBe(['ZZ0002']);

        $this->getJson('/admin/orders?order_status[]=NOT_A_STATUS')->assertStatus(400);
        $this->getJson('/admin/orders?sort=password')->assertStatus(400);
    });

    it('sorts by the last payment rejection', function () {
        $this->makeOrder(attributes: ['order_number' => 'RJ0001', 'last_payment_rejected_at' => now()->subDay()]);
        $this->makeOrder(attributes: ['order_number' => 'RJ0002', 'last_payment_rejected_at' => now()]);

        expect(listedNumbers($this->get('/admin/orders?sort=rejected&direction=desc'))[0])->toBe('RJ0002')
            ->and(listedNumbers($this->get('/admin/orders?sort=rejected&direction=asc'))[0])->toBe('RJ0001');
    });

    it('lists stale unconfirmed orders and cancels nothing (acceptance 20, test 15)', function () {
        [$old] = $this->makeOrder(attributes: ['order_number' => 'ST0001']);
        [$fresh] = $this->makeOrder(attributes: ['order_number' => 'ST0002']);
        DB::table('orders')->where('id', $old->id)->update(['created_at' => now()->subHours(50)]);

        expect(listedNumbers($this->get('/admin/orders?stale=1')))->toBe(['ST0001']);

        $this->travel(5)->days();
        expect(listedNumbers($this->get('/admin/orders?stale=1')))->toHaveCount(2);
        expect(DB::table('orders')->whereIn('id', [$old->id, $fresh->id])->pluck('order_status')->unique()->all())->toBe(['PENDING_CONFIRMATION']);
    });

    it('finds the COD discrepancy through a computed filter (acceptance 12)', function () {
        $this->makeOrder(M::COD, O::DELIVERED, P::PENDING_COLLECTION, S::DELIVERED, attributes: ['order_number' => 'CD0001']);
        $this->makeOrder(M::COD, O::DELIVERED, P::PAID_COLLECTED, S::DELIVERED, attributes: ['order_number' => 'CD0002']);

        expect(listedNumbers($this->get('/admin/orders?cod_discrepancy=1')))->toBe(['CD0001']);
        $this->get('/admin/orders?attention=1')->assertSee('data-badge="discrepancy"', false);
    });

    it('paginates (test 19)', function () {
        foreach (range(1, 3) as $i) {
            $this->makeOrder();
        }

        expect(listedNumbers($this->get('/admin/orders?pageSize=2')))->toHaveCount(2)
            ->and(listedNumbers($this->get('/admin/orders?pageSize=2&page=2')))->toHaveCount(1);
        $this->getJson('/admin/orders?pageSize=500')->assertStatus(400);
    });
});

describe('order detail', function () {
    it('shows the customer, address discriminators, items, coupon snapshot and the empty slots (acceptance 3, 14, 25)', function () {
        [$order] = $this->makeOrder(attributes: [
            'order_number' => 'DT0001', 'coupon_code' => 'EID10', 'discount_type' => 'PERCENTAGE', 'discount_amount' => '100.00',
            'eligible_subtotal' => '1000.00', 'subtotal' => '1000.00', 'shipping_amount' => '60.00', 'total_amount' => '960.00',
        ]);

        $html = $this->get('/admin/orders/DT0001')->assertOk()->getContent();

        expect($html)->toContain('DT0001')->toContain('Ward: Ward 19')->toContain('Thana: Gulshan')
            ->toContain('data-testid="coupon-line"')->toContain('EID10')
            ->toContain('data-slot="customer-risk"')->toContain('data-slot="shipment"')
            ->toContain('data-testid="action-bar"')->toContain('Guest');

        // The snapshot survives the coupon being archived or edited: it is read from the order, never the coupon.
        $this->getJson('/admin/orders/DT0001')->assertJsonPath('data.appliedCoupon.code', 'EID10')->assertJsonPath('data.appliedCoupon.discountAmount', '100.00');
    });

    it('is the same shape for a guest and a registered customer, with isGuestOrder set correctly (acceptance 3)', function () {
        $registered = Customer::factory()->registered()->create();
        $this->makeOrder(attributes: ['order_number' => 'GS0001']);
        $this->makeOrder(attributes: ['order_number' => 'RG0001', 'customer_id' => $registered->id]);

        $guest = $this->getJson('/admin/orders/GS0001')->assertOk();
        $reg = $this->getJson('/admin/orders/RG0001')->assertOk();

        expect($guest->json('data.isGuestOrder'))->toBeTrue()->and($reg->json('data.isGuestOrder'))->toBeFalse()
            ->and(array_keys($guest->json('data')))->toBe(array_keys($reg->json('data')));
    });

    it('answers 404 for an unknown order', function () {
        $this->getJson('/admin/orders/NOPE99')->assertNotFound();
        $this->getJson('/admin/orders/NOPE99/history')->assertNotFound();
    });

    it('returns the history of all three statuses', function () {
        [$order] = $this->makeOrder(order: O::PENDING_CONFIRMATION, payment: P::PENDING_VERIFICATION);
        $this->postJson('/admin/orders/'.$order->order_number.'/payment/verify')->assertOk();

        $rows = $this->getJson('/admin/orders/'.$order->order_number.'/history')->assertOk()->json('data');

        expect($rows)->toHaveCount(1)->and($rows[0]['field'])->toBe('payment_status')->and($rows[0]['by'])->toBe($this->admin->user_identifier);
    });
});

describe('order information edit (acceptance 17, 18, test 13)', function () {
    it('rejects status, amount, coupon and line-item fields', function () {
        [$order] = $this->makeOrder();

        foreach (['total_amount' => 1, 'order_status' => 'DELIVERED', 'payment_status' => 'PAID_VERIFIED', 'coupon_code' => 'X', 'items' => [], 'subtotal' => 1, 'customer_id' => 'x'] as $field => $value) {
            $this->patchJson('/admin/orders/'.$order->order_number, [$field => $value])->assertStatus(400);
        }
        expect(DB::table('orders')->where('id', $order->id)->value('total_amount'))->toBe('1060.00')
            ->and($this->statuses($order)['order'])->toBe('PENDING_CONFIRMATION');
    });

    it('saves permitted fields trimmed and audits the previous and new values', function () {
        [$order] = $this->makeOrder(attributes: ['delivery_instructions' => 'Call first']);

        $this->patchJson('/admin/orders/'.$order->order_number, ['delivery_instructions' => '  Leave with the guard  ', 'internal_note' => 'VIP'])->assertOk();

        expect(DB::table('orders')->where('id', $order->id)->value('delivery_instructions'))->toBe('Leave with the guard');
        $audit = AuditLog::query()->where('entity_id', $order->id)->where('action', 'order_updated')->firstOrFail();
        expect($audit->previous_value['delivery_instructions'])->toBe('Call first')
            ->and($audit->new_value['delivery_instructions'])->toBe('Leave with the guard')
            ->and($audit->actor_user_id)->toBe($this->admin->id);
    });

    it('bounds delivery instructions to 250 characters and validates the phone', function () {
        [$order] = $this->makeOrder();

        $this->patchJson('/admin/orders/'.$order->order_number, ['delivery_instructions' => str_repeat('a', 251)])->assertStatus(400);
        $this->patchJson('/admin/orders/'.$order->order_number, ['phone_number' => '12345'])->assertStatus(400);
        $this->patchJson('/admin/orders/'.$order->order_number, ['phone_number' => '+8801712345678'])->assertOk();
        expect(DB::table('orders')->where('id', $order->id)->value('phone_number'))->toBe('01712345678');
    });

    it('locks contact, address and instructions once a shipment exists, but the internal note still saves (acceptance 18)', function () {
        [$order] = $this->makeOrder(order: O::PROCESSING, payment: P::PAID_VERIFIED, shipment: S::CREATED);

        $this->patchJson('/admin/orders/'.$order->order_number, ['detailed_address' => 'New road'])->assertStatus(409)->assertJsonPath('error.code', 'ORDER_LOCKED_FOR_EDIT');
        $this->patchJson('/admin/orders/'.$order->order_number, ['delivery_instructions' => 'New'])->assertStatus(409);
        $this->patchJson('/admin/orders/'.$order->order_number, ['internal_note' => 'Parcel at hub'])->assertOk();
    });
});

describe('dashboard (acceptance 24)', function () {
    it('counts match the underlying queries', function () {
        $this->makeOrder(order: O::PENDING_CONFIRMATION, payment: P::PENDING_VERIFICATION);
        $this->makeOrder(order: O::PENDING_CONFIRMATION, payment: P::REJECTED);
        $this->makeOrder(M::COD, O::COD_VERIFICATION_PENDING, P::PENDING_COLLECTION);
        $this->makeOrder(M::COD, O::DELIVERED, P::PENDING_COLLECTION, S::DELIVERED);
        $this->makeOrder(order: O::PROCESSING, payment: P::PAID_VERIFIED, shipment: S::CREATION_FAILED);
        [$stale] = $this->makeOrder();
        DB::table('orders')->where('id', $stale->id)->update(['created_at' => now()->subHours(40)]);

        $data = $this->getJson('/admin/dashboard/summary')->assertOk()->json('data');

        expect($data)->toMatchArray([
            'awaitingBkashVerification' => 2, 'rejectedAwaitingResubmission' => 1, 'codAwaitingConfirmation' => 1,
            'codCollectionDiscrepancies' => 1, 'shipmentCreationFailed' => 1, 'staleUnconfirmed' => 1, 'totalOrders' => 6,
        ]);
        $this->get('/admin')->assertOk()->assertSee('data-testid="counter"', false);
    });

    it('ignores a malformed or future since', function () {
        $this->makeOrder();

        $this->getJson('/admin/dashboard/summary?since=not-a-date')->assertOk()->assertJsonPath('data.newOrders', 1);
        $this->getJson('/admin/dashboard/summary?since='.urlencode(now()->addYear()->toIso8601String()))->assertOk()->assertJsonPath('data.newOrders', 1);
        $this->getJson('/admin/dashboard/summary?since='.urlencode(now()->addMinute()->subYear()->toIso8601String()))->assertJsonPath('data.newOrders', 1);
    });
});
