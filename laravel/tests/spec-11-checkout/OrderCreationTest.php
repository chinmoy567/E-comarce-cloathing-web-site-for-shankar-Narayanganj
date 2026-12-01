<?php

use App\Enums\CartStatus;
use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Models\Coupon;
use App\Models\CouponUsage;
use App\Models\Customer;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderStatusHistory;
use App\Models\ProductVariant;
use App\Models\Shipment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\CartHelpers;
use Tests\Support\StorefrontHelpers;

/*
| Spec 11: order creation (03-payment-order 3, 02-customer 2.3/2.9, 10-coupon 8.15b). Integration tests against the
| real test database. Ported from backend/tests/spec-11-checkout/checkout.api.test.ts and extended to the spec's
| "Tests required" list. The two-process races are in OrderConcurrencyTest.
*/

uses(RefreshDatabase::class, StorefrontHelpers::class, CartHelpers::class);

beforeEach(function () {
    $this->resetStorefrontState();
    (new Database\Seeders\GeographySeeder)->run();
    config(['frabrilike.checkout.bkash_merchant_number' => '01700000000', 'frabrilike.checkout.cod_enabled' => true]);
});

function guestFields(array $override = []): array
{
    return $override + [
        'full_name' => 'Rahim Uddin',
        'phone_number' => '01712345678',
        'email' => null,
        'division' => 'Dhaka',
        'district' => 'Dhaka',
        'area_unit_type' => 'THANA',
        'area_unit_name' => 'Gulshan',
        'ward_unit_type' => 'WARD',
        'ward_unit_name' => 'Ward 19',
        'detailed_address' => 'House 7, Road 3',
        'postal_code' => '1212',
    ];
}

function orderBody(array $override = [], array $guest = []): array
{
    return $override + [
        'idempotency_key' => (string) Str::uuid(),
        'payment_method' => 'COD',
        'guest' => guestFields($guest),
    ];
}

/** A guest with a cart holding $quantity of a fresh product priced $price. Returns [cookie, variant]. */
function guestWithCart(object $t, string $price = '1000.00', int $quantity = 2, int $stock = 10): array
{
    // The helpers are protected methods of the test case, so this runs bound to it.
    return (function () use ($price, $quantity, $stock) {
        $variant = $this->makeProduct(['base_price' => $price], $stock)->variants->first();
        $cookie = $this->newGuest();
        $this->addTo($cookie, $variant->id, $quantity)->assertOk();

        return [$cookie, $variant];
    })->call($t);
}

function place(object $t, string $cookie, array $body)
{
    return (fn () => $this->asGuest($cookie)->postJson('/api/orders', $body))->call($t);
}

function checkoutStockOf(ProductVariant $variant): int
{
    return (int) DB::table('product_variants')->where('id', $variant->id)->value('stock_quantity');
}

describe('initial state (§5.21, §3.1, §3.2)', function () {
    it('creates a COD order in COD_VERIFICATION_PENDING / PENDING_COLLECTION / NOT_CREATED with its history', function () {
        [$cookie, $variant] = guestWithCart($this);

        $response = place($this, $cookie, orderBody())->assertCreated();

        $order = Order::query()->firstOrFail();
        expect($response->json('data.orderNumber'))->toMatch('/^FBK-\d{8}-[A-Z2-9]{6}$/')
            ->and($order->order_status)->toBe(OrderStatus::COD_VERIFICATION_PENDING)
            ->and($order->payment_status)->toBe(PaymentStatus::PENDING_COLLECTION)
            ->and($response->json('data.shipmentStatus'))->toBe('NOT_CREATED')
            ->and(Shipment::query()->where('order_id', $order->id)->value('shipment_status'))->toBe(\App\Enums\ShipmentStatus::NOT_CREATED)
            ->and($response->json('data.cod.amountDue'))->toBe($order->total_amount)
            ->and($response->json('data.bkash'))->toBeNull()
            // Three independent history rows, one per status field, written at creation (§5.21.11).
            ->and(OrderStatusHistory::query()->where('order_id', $order->id)->get()->mapWithKeys(fn ($h) => [$h->status_field->value => $h->new_status])->sortKeys()->all())
            ->toBe(['order_status' => 'COD_VERIFICATION_PENDING', 'payment_status' => 'PENDING_COLLECTION', 'shipment_status' => 'NOT_CREATED'])
            ->and(OrderStatusHistory::query()->where('order_id', $order->id)->whereNotNull('previous_status')->count())->toBe(0)
            // No stock moves at placement (§5.1): it leaves at CONFIRMED.
            ->and(checkoutStockOf($variant))->toBe(10);
    });

    it('creates a bKash order in PENDING_CONFIRMATION / PENDING_VERIFICATION and shows the discounted total to send', function () {
        [$cookie] = guestWithCart($this);

        $response = place($this, $cookie, orderBody(['payment_method' => 'BKASH']))->assertCreated();

        $order = Order::query()->firstOrFail();
        expect($order->order_status)->toBe(OrderStatus::PENDING_CONFIRMATION)
            ->and($order->payment_status)->toBe(PaymentStatus::PENDING_VERIFICATION)
            ->and($response->json('data.bkash.amountToSend'))->toBe($order->total_amount)
            ->and($response->json('data.bkash.merchantNumber'))->toBe('01700000000')
            ->and($response->json('data.cod'))->toBeNull();
    });

    it('snapshots the lines, the address and the delivery instructions, and converts the cart', function () {
        [$cookie, $variant] = guestWithCart($this, '500.00', 3);

        place($this, $cookie, orderBody(['delivery_instructions' => 'Call at the gate'], ['area_unit_type' => 'UPAZILA', 'ward_unit_type' => 'UNION']))->assertCreated();

        $order = Order::query()->firstOrFail();
        $line = OrderItem::query()->where('order_id', $order->id)->firstOrFail();
        expect($line->quantity)->toBe(3)
            ->and($line->unit_price)->toBe('500.00')
            ->and($line->line_total)->toBe('1500.00')
            ->and($line->product_variant_id)->toBe($variant->id)
            ->and($order->subtotal)->toBe('1500.00')
            ->and($order->delivery_instructions)->toBe('Call at the gate')
            ->and($order->area_unit_type->value)->toBe('UPAZILA')
            ->and($order->ward_unit_type->value)->toBe('UNION')
            ->and($order->phone_number)->toBe('01712345678')
            ->and($this->anonymousCart($cookie)->status)->toBe(CartStatus::CONVERTED)
            ->and($this->anonymousCart($cookie)->converted_order_id)->toBe($order->id);
    });

    it('lets the database refuse a total that is not subtotal - discount + shipping (acceptance 13)', function () {
        [$cookie] = guestWithCart($this);
        place($this, $cookie, orderBody())->assertCreated();

        expect(fn () => DB::update('UPDATE orders SET total_amount = total_amount + 1'))->toThrow(\Illuminate\Database\QueryException::class);
    });
});

describe('no client-supplied economics (§8.16, §11.8)', function () {
    it('rejects every money field and every status field in the body', function (string $field) {
        [$cookie] = guestWithCart($this);

        place($this, $cookie, orderBody([$field => '1.00']))->assertStatus(400)->assertJsonPath('error.details.0.field', $field);

        expect(Order::query()->count())->toBe(0);
    })->with(['total_amount', 'subtotal', 'discount_amount', 'shipping_amount', 'order_status', 'payment_status', 'lines']);

    it('reads the price at placement, not the price the customer saw in the cart (test 15)', function () {
        [$cookie, $variant] = guestWithCart($this, '1000.00', 2);
        $this->cartOf($cookie); // the customer looked at 2,000
        DB::table('products')->where('id', $variant->product_id)->update(['base_price' => '1200.00']);

        place($this, $cookie, orderBody())->assertCreated();

        expect(Order::query()->firstOrFail()->subtotal)->toBe('2400.00');
    });

    it('rejects a payment method that is not offered', function () {
        [$cookie] = guestWithCart($this);
        config(['frabrilike.checkout.bkash_merchant_number' => null]);

        place($this, $cookie, orderBody(['payment_method' => 'BKASH']))->assertStatus(422)->assertJsonPath('error.code', 'PAYMENT_METHOD_UNAVAILABLE');
        expect(Order::query()->count())->toBe(0);
    });
});

describe('cart checks (§2.9.3 step 5)', function () {
    it('refuses an empty cart', function () {
        $cookie = $this->newGuest();

        place($this, $cookie, orderBody())->assertStatus(422)->assertJsonPath('error.code', 'CART_EMPTY');
    });

    it('refuses an out-of-stock line with ITEMS_UNAVAILABLE and creates nothing (acceptance 22)', function () {
        [$cookie, $variant] = guestWithCart($this, '1000.00', 2, 5);
        DB::table('product_variants')->where('id', $variant->id)->update(['stock_quantity' => 0]);

        place($this, $cookie, orderBody())->assertStatus(409)->assertJsonPath('error.code', 'ITEMS_UNAVAILABLE');

        expect(Order::query()->count())->toBe(0)->and($this->anonymousCart($cookie)->status)->toBe(CartStatus::ACTIVE);
    });

    it('cannot order the same cart twice under two different keys', function () {
        [$cookie] = guestWithCart($this);
        place($this, $cookie, orderBody())->assertCreated();

        place($this, $cookie, orderBody())->assertStatus(422)->assertJsonPath('error.code', 'CART_EMPTY');
        expect(Order::query()->count())->toBe(1);
    });
});

describe('guest validation order (§2.9.3)', function () {
    it('reports the earliest failing step', function (array $guest, string $field) {
        [$cookie] = guestWithCart($this);

        place($this, $cookie, orderBody([], $guest))
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'GUEST_FIELDS_INVALID')
            ->assertJsonPath('error.details.0.field', 'guest.'.$field);

        expect(Order::query()->count())->toBe(0)->and(Customer::query()->count())->toBe(0);
    })->with([
        'missing division before bad phone' => [['division' => '', 'phone_number' => '123'], 'division'],
        'bad phone before bad email' => [['phone_number' => '12345', 'email' => 'not-an-email'], 'phone_number'],
        'bad area type before bad email' => [['area_unit_type' => 'CITY', 'email' => 'nope'], 'area_unit_type'],
        'bad email last' => [['email' => 'nope'], 'email'],
        'district outside the division' => [['division' => 'Dhaka', 'district' => 'Sylhet'], 'district'],
    ]);

    it('fails the guest rules before it looks at the cart', function () {
        $cookie = $this->newGuest(); // empty cart AND a bad phone: the phone is reported

        place($this, $cookie, orderBody([], ['phone_number' => '123']))->assertJsonPath('error.code', 'GUEST_FIELDS_INVALID');
    });
});

describe('customer reference (§2.9.4)', function () {
    it('makes one customer row and no login for two guest orders from one phone (test 8)', function () {
        [$one] = guestWithCart($this);
        $this->defaultCookies = []; // a different visitor's browser
        [$two] = guestWithCart($this);

        place($this, $one, orderBody())->assertCreated();
        place($this, $two, orderBody())->assertCreated();

        expect(Customer::query()->where('phone_number', '01712345678')->count())->toBe(1)
            ->and(Customer::query()->firstOrFail()->account_type->value)->toBe('GUEST')
            ->and(User::query()->count())->toBe(0)
            ->and(Order::query()->distinct()->count('customer_id'))->toBe(1);
    });

    it('attaches to a registered customer with the same phone without overwriting their profile (acceptance 12)', function () {
        $registered = Customer::factory()->registered()->create(['phone_number' => '01712345678', 'full_name' => 'Saved Name', 'detailed_address' => 'Saved address']);
        [$cookie] = guestWithCart($this);

        place($this, $cookie, orderBody())->assertCreated();

        $registered->refresh();
        $order = Order::query()->firstOrFail();
        expect($order->customer_id)->toBe($registered->id)
            ->and($registered->full_name)->toBe('Saved Name')
            ->and($registered->detailed_address)->toBe('Saved address')
            ->and($registered->account_type->value)->toBe('REGISTERED')
            // The order still carries what this checkout said.
            ->and($order->full_name)->toBe('Rahim Uddin');
    });
});

describe('registered checkout (§2.3)', function () {
    function signedInCustomer(object $t, array $profile = []): array
    {
        $user = User::factory()->customer()->create();
        $customer = Customer::query()->findOrFail($user->customer_id);
        $customer->forceFill($profile)->save();

        return [$user, $customer];
    }

    it('uses the saved profile address and refuses an address in the body (acceptance 10)', function () {
        [$user, $customer] = signedInCustomer($this, ['detailed_address' => 'Saved house', 'district' => 'Dhaka']);
        $variant = $this->makeProduct(['base_price' => '800.00'])->variants->first();
        $cart = \App\Models\Cart::factory()->forCustomer($customer)->create();
        \App\Models\CartItem::factory()->create(['cart_id' => $cart->id, 'product_variant_id' => $variant->id, 'quantity' => 1]);

        $body = ['idempotency_key' => (string) Str::uuid(), 'payment_method' => 'COD'];
        $this->actingAs($user, 'customer')->postJson('/api/orders', $body + ['guest' => guestFields(['detailed_address' => 'Hacked'])])->assertStatus(400);
        $this->actingAs($user, 'customer')->postJson('/api/orders', $body)->assertCreated();

        $order = Order::query()->firstOrFail();
        expect($order->customer_id)->toBe($customer->id)
            ->and($order->detailed_address)->toBe('Saved house')
            ->and($order->full_name)->toBe($customer->full_name);

        // Editing the profile afterwards does not touch the placed order (test 20).
        $customer->forceFill(['detailed_address' => 'Moved'])->save();
        expect($order->refresh()->detailed_address)->toBe('Saved house');
    });

    it('blocks an incomplete profile on the server and names what is missing (test 7, acceptance 9)', function () {
        [$user, $customer] = signedInCustomer($this, ['detailed_address' => '']);
        $variant = $this->makeProduct()->variants->first();
        $cart = \App\Models\Cart::factory()->forCustomer($customer)->create();
        \App\Models\CartItem::factory()->create(['cart_id' => $cart->id, 'product_variant_id' => $variant->id, 'quantity' => 1]);

        $this->actingAs($user, 'customer')
            ->postJson('/api/orders', ['idempotency_key' => (string) Str::uuid(), 'payment_method' => 'COD'])
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'PROFILE_INCOMPLETE')
            ->assertJsonPath('error.details.0.field', 'detailedAddress');

        expect(Order::query()->count())->toBe(0)->and($cart->fresh()->status)->toBe(CartStatus::ACTIVE);
    });
});

describe('idempotency (§3.1, test 4)', function () {
    it('replays the same key as the same order, not a second one (acceptance 3)', function () {
        [$cookie] = guestWithCart($this);
        $body = orderBody();

        $first = place($this, $cookie, $body)->assertCreated();
        $again = place($this, $cookie, $body)->assertOk();

        expect($again->json('data.orderNumber'))->toBe($first->json('data.orderNumber'))
            ->and(Order::query()->count())->toBe(1)
            ->and(Customer::query()->count())->toBe(1);
    });

    it('rejects the same key with different content (acceptance 4)', function () {
        [$cookie] = guestWithCart($this);
        $body = orderBody();
        place($this, $cookie, $body)->assertCreated();

        place($this, $cookie, ['payment_method' => 'BKASH'] + $body)->assertStatus(422)->assertJsonPath('error.code', 'IDEMPOTENCY_KEY_REUSED');
        place($this, $cookie, ['guest' => guestFields(['detailed_address' => 'Elsewhere'])] + $body)->assertStatus(422)->assertJsonPath('error.code', 'IDEMPOTENCY_KEY_REUSED');
        expect(Order::query()->count())->toBe(1);
    });

    it('rejects the same key for a different cart', function () {
        [$cookie] = guestWithCart($this);
        $body = orderBody();
        place($this, $cookie, $body)->assertCreated();

        // A new cart under the same key (the old one is converted, so the visitor gets a fresh cart cookie).
        $other = $this->makeProduct()->variants->first();
        $fresh = $this->cartCookie($this->addTo($cookie, $other->id, 1));

        place($this, $fresh, $body)->assertStatus(422)->assertJsonPath('error.code', 'IDEMPOTENCY_KEY_REUSED');
        expect(Order::query()->count())->toBe(1);
    });

    it('answers an in-flight duplicate with REQUEST_IN_PROGRESS (acceptance 5)', function () {
        [$cookie] = guestWithCart($this);
        $body = orderBody();
        $lock = \Illuminate\Support\Facades\Cache::lock('order-create:'.hash('sha256', $body['idempotency_key']), 30);
        expect($lock->get())->toBeTrue();

        place($this, $cookie, $body)->assertStatus(409)->assertJsonPath('error.code', 'REQUEST_IN_PROGRESS');

        $lock->release();
        expect(Order::query()->count())->toBe(0);
        place($this, $cookie, $body)->assertCreated();
    });

    it('requires a uuid key', function () {
        [$cookie] = guestWithCart($this);

        place($this, $cookie, orderBody(['idempotency_key' => 'abc']))->assertStatus(400);
        place($this, $cookie, ['payment_method' => 'COD', 'guest' => guestFields()])->assertStatus(400);
    });
});

describe('coupons at placement (§8.15b, test 9)', function () {
    function couponOrderTotals(): array
    {
        $order = Order::query()->firstOrFail();

        return [$order, (float) $order->subtotal, (float) $order->discount_amount, (float) $order->shipping_amount, (float) $order->total_amount];
    }

    it('applies a 10% coupon, adds shipping after the discount and snapshots the coupon (acceptance 14, 18)', function () {
        $coupon = Coupon::factory()->create(['code' => 'TEN', 'discount_value' => '10.00']);
        [$cookie] = guestWithCart($this, '1500.00', 2); // 3,000

        $response = place($this, $cookie, orderBody(['coupon_code' => 'ten']))->assertCreated();

        [$order, $subtotal, $discount, $shipping, $total] = couponOrderTotals();
        expect($subtotal)->toBe(3000.0)
            ->and($discount)->toBe(300.0)
            ->and($total)->toBe($subtotal - $discount + $shipping)
            ->and($order->coupon_code)->toBe('TEN')
            ->and($order->discount_type->value)->toBe('PERCENTAGE')
            ->and($order->eligible_subtotal)->toBe('3000.00')
            ->and($order->coupon_id)->toBe($coupon->id)
            ->and($response->json('data.appliedCoupon.code'))->toBe('TEN')
            ->and($response->json('data.bkash'))->toBeNull()
            ->and(CouponUsage::query()->where('order_id', $order->id)->count())->toBe(1)
            ->and($coupon->refresh()->usage_count)->toBe(1);
    });

    it('uses the code applied on the cart page when the body names none', function () {
        Coupon::factory()->create(['code' => 'CARTCODE', 'discount_value' => '10.00']);
        [$cookie] = guestWithCart($this, '1000.00', 1);
        $this->asGuest($cookie)->postJson('/api/cart/coupon', ['code' => 'CARTCODE'])->assertOk();

        place($this, $cookie, orderBody())->assertCreated();

        expect(Order::query()->firstOrFail()->coupon_code)->toBe('CARTCODE');
    });

    it('fails the order, never silently drops the discount, when the coupon is disabled after the preview (acceptance 15)', function (callable $break, string $code) {
        $coupon = Coupon::factory()->create(['code' => 'BREAKME']);
        [$cookie] = guestWithCart($this);
        $this->asGuest($cookie)->postJson('/api/checkout/validate', ['couponCode' => 'BREAKME', 'delivery' => ['district' => 'Dhaka', 'areaUnitType' => 'THANA']])
            ->assertOk()->assertJsonPath('data.appliedCoupon.code', 'BREAKME');

        $break($coupon);

        place($this, $cookie, orderBody(['coupon_code' => 'BREAKME']))->assertStatus(422)->assertJsonPath('error.code', 'COUPON_INVALID');

        expect(Order::query()->count())->toBe(0)
            ->and(CouponUsage::query()->count())->toBe(0)
            ->and($this->anonymousCart($cookie)->status)->toBe(CartStatus::ACTIVE);
    })->with([
        'disabled' => [fn (Coupon $c) => $c->forceFill(['status' => \App\Enums\CouponStatus::DISABLED])->save(), 'disabled'],
        'expired' => [fn (Coupon $c) => $c->forceFill(['expires_at' => now()->subMinute()])->save(), 'expired'],
        'exhausted' => [fn (Coupon $c) => $c->forceFill(['usage_limit' => 1, 'usage_count' => 1])->save(), 'exhausted'],
        'minimum raised past the cart' => [fn (Coupon $c) => $c->forceFill(['minimum_order_amount' => '999999.00'])->save(), 'minimum'],
    ]);

    it('ignores nothing: an unknown code fails the order with the specific message', function () {
        [$cookie] = guestWithCart($this);

        place($this, $cookie, orderBody(['coupon_code' => 'NOPE']))->assertStatus(422)
            ->assertJsonPath('error.code', 'COUPON_INVALID')
            ->assertJsonPath('error.message', 'Invalid coupon code.');
    });

    it('keeps the coupon snapshot when the coupon is edited or archived later (test 13)', function () {
        $coupon = Coupon::factory()->create(['code' => 'KEEP', 'discount_value' => '10.00']);
        [$cookie] = guestWithCart($this, '1000.00', 1);
        place($this, $cookie, orderBody(['coupon_code' => 'KEEP']))->assertCreated();
        $order = Order::query()->firstOrFail();
        $before = [$order->discount_amount, $order->coupon_code, $order->discount_type, $order->eligible_subtotal, $order->total_amount];

        $coupon->forceFill(['discount_value' => '50.00', 'status' => \App\Enums\CouponStatus::DISABLED, 'is_archived' => true])->save();

        $order->refresh();
        expect([$order->discount_amount, $order->coupon_code, $order->discount_type, $order->eligible_subtotal, $order->total_amount])->toEqual($before);
    });
});

describe('atomicity (§3, test 5)', function () {
    it('leaves nothing behind when inserting the lines fails', function () {
        $coupon = Coupon::factory()->create(['code' => 'ATOM']);
        [$cookie] = guestWithCart($this);
        OrderItem::creating(fn () => throw new RuntimeException('injected failure at the line insert'));

        place($this, $cookie, orderBody(['coupon_code' => 'ATOM']))->assertStatus(500);

        OrderItem::flushEventListeners();
        expect(Order::query()->count())->toBe(0)
            ->and(Shipment::query()->count())->toBe(0)
            ->and(OrderStatusHistory::query()->count())->toBe(0)
            ->and(CouponUsage::query()->count())->toBe(0)
            ->and($coupon->refresh()->usage_count)->toBe(0)
            ->and($this->anonymousCart($cookie)->status)->toBe(CartStatus::ACTIVE);
    });

    it('rolls the whole order back when the coupon redemption fails at the last step', function () {
        $coupon = Coupon::factory()->create(['code' => 'ATOM2']);
        [$cookie] = guestWithCart($this);
        CouponUsage::creating(fn () => throw new RuntimeException('injected failure at the usage record'));

        place($this, $cookie, orderBody(['coupon_code' => 'ATOM2']))->assertStatus(500);
        CouponUsage::flushEventListeners();

        expect(Order::query()->count())->toBe(0)
            ->and(OrderItem::query()->count())->toBe(0)
            ->and(Shipment::query()->count())->toBe(0)
            ->and(OrderStatusHistory::query()->count())->toBe(0)
            ->and($coupon->refresh()->usage_count)->toBe(0)
            ->and($this->anonymousCart($cookie)->status)->toBe(CartStatus::ACTIVE)
            ->and(Customer::query()->count())->toBe(0);
    });

    it('frees the key after a failure, so a corrected retry with the same key succeeds', function () {
        [$cookie] = guestWithCart($this);
        $body = orderBody();
        OrderItem::creating(fn () => throw new RuntimeException('boom'));
        place($this, $cookie, $body)->assertStatus(500);
        OrderItem::flushEventListeners();

        place($this, $cookie, $body)->assertCreated();
        expect(Order::query()->count())->toBe(1);
    });
});

describe('what a customer can never set (security §3)', function () {
    it('has no customer-reachable route that takes a status', function () {
        $routes = collect(\Illuminate\Support\Facades\Route::getRoutes()->getRoutes())
            ->filter(fn ($r) => str_starts_with($r->uri(), 'api/orders') || str_starts_with($r->uri(), 'checkout'));

        expect($routes->map(fn ($r) => $r->getActionName())->unique()->values()->all())->not->toBeEmpty();
        foreach (['status', 'order_status', 'payment_status'] as $field) {
            expect(array_key_exists($field, (new \App\Http\Requests\Storefront\CreateOrderRequest)->rules()))->toBeFalse()
                ->and(array_key_exists($field, (new \App\Http\Requests\Storefront\PaymentSubmissionRequest)->rules()))->toBeFalse();
        }
    });
});

describe('checkout pages', function () {
    it('keeps the Back / Continue bar above the 56px phone tabs so a customer can tap it (phone-width finding)', function () {
        [$cookie] = guestWithCart($this, '700.00', 2);

        $html = $this->asGuest($cookie)->get('/checkout')->assertOk()->getContent();

        expect($html)->toContain('fixed inset-x-0 bottom-14 z-30 border-t border-border bg-white p-md md:static')
            ->and($html)->not->toContain('fixed inset-x-0 bottom-0 z-30 border-t border-border bg-white p-md md:static');
    });

    it('opens the checkout page with the server-side summary for a guest, with no account prompt', function () {
        [$cookie] = guestWithCart($this, '700.00', 2);

        $page = $this->asGuest($cookie)->get('/checkout')->assertOk();

        $page->assertSee('Checkout')->assertSee('৳ 1,400.00')->assertSee('Step 1/3');
        expect(strtolower($page->getContent()))->not->toContain('continue as guest');
    });

    it('sends an empty cart back to the cart page', function () {
        $this->asGuest($this->newGuest())->get('/checkout')->assertRedirect(route('cart'));
    });

    it('sends a signed-in customer with an incomplete profile to the profile page', function () {
        [$user, $customer] = signedInCustomer($this, ['ward_unit_name' => '']);
        $variant = $this->makeProduct()->variants->first();
        $cart = \App\Models\Cart::factory()->forCustomer($customer)->create();
        \App\Models\CartItem::factory()->create(['cart_id' => $cart->id, 'product_variant_id' => $variant->id, 'quantity' => 1]);

        $this->actingAs($user, 'customer')->get('/checkout')->assertRedirect(route('account.profile'));
    });

    it('keeps the views free of any sign-in or account prompt (acceptance 27)', function () {
        foreach (glob(resource_path('views/storefront/checkout/*.blade.php')) as $file) {
            expect(preg_match('/register|sign in|log in|continue as guest/i', file_get_contents($file)))->toBe(0, basename($file));
        }
    });

    it('opens the confirmation page only for the browser that placed the order (§2.9.7)', function () {
        [$cookie] = guestWithCart($this);
        $number = place($this, $cookie, orderBody())->assertCreated()->json('data.orderNumber');

        // The order number alone opens nothing.
        $this->flushSession();
        $this->get(route('checkout.confirmation', $number))->assertNotFound();

        // The placing session does, and the page promises no tracking yet and prompts no account.
        $page = $this->withSession(['checkout.placed.'.Order::query()->value('id') => now()->getTimestamp()])->get(route('checkout.confirmation', $number))->assertOk();
        $page->assertSee('Order Confirmed')->assertSee($number)->assertSee('once it has been created by the courier');
        // The page's own content (not the site header) never prompts for an account (§2.9.8).
        preg_match('#<main[^>]*>(.*)</main>#s', $page->getContent(), $main);
        expect(strtolower($main[1] ?? ''))->not->toContain('account')->not->toContain('password');
    });

    it('gives the placing browser a working confirmation link in the response', function () {
        [$cookie] = guestWithCart($this);
        $session = $this->asGuest($cookie)->postJson('/api/orders', orderBody());
        $session->assertCreated();

        expect($session->json('data.confirmationUrl'))->toContain('/checkout/confirmation/'.$session->json('data.orderNumber'));
        expect(session('checkout.placed.'.Order::query()->value('id')))->toBeInt();
    });

    it('serves the checkout config without a secret', function () {
        $this->getJson('/api/checkout/config')->assertOk()
            ->assertJsonPath('data.paymentMethods', ['COD', 'BKASH'])
            ->assertJsonPath('data.bkashMerchantNumber', '01700000000');

        config(['frabrilike.checkout.bkash_merchant_number' => null]);
        $this->getJson('/api/checkout/config')->assertJsonPath('data.paymentMethods', ['COD'])->assertJsonPath('data.bkashMerchantNumber', null);
    });
});
