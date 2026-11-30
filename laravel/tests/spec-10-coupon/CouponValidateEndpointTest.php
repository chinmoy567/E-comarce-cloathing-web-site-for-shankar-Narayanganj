<?php

use App\Enums\CustomerEligibility;
use App\Models\Coupon;
use App\Models\CouponUsage;
use App\Models\Customer;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\Support\CartHelpers;
use Tests\Support\StorefrontHelpers;

/*
| Spec 10 acceptance 6-7, 14-16, 24 and tests 8, 14-16, 22 over HTTP: the public preview endpoint, the cart-page apply and
| remove routes, and the cart page that shows the server's discount. The cart is the server-side cart, so every request
| below sends a code and a cart cookie, never a price.
*/

uses(RefreshDatabase::class, StorefrontHelpers::class, CartHelpers::class);

beforeEach(function () {
    $this->resetStorefrontState();
    $this->product = $this->makeProduct(['base_price' => '1250.00'], 20);
    $this->variant = $this->product->variants->first();
    $this->cookie = $this->newGuest();
    $this->addTo($this->cookie, $this->variant->id, 2); // a 2,500.00 cart
    // Defined here so it runs in the test's scope and may call the protected cookie helpers.
    $this->validateCode = fn (string $code, array $extra = []) => $this->asGuest($this->cookie)->postJson('/api/coupons/validate', ['code' => $code] + $extra);
});

describe('POST /api/coupons/validate', function () {
    it('previews a valid coupon for a guest from the server cart (acceptance 16, 11)', function () {
        Coupon::factory()->create(['code' => 'SAVE20', 'discount_value' => '20.00']);

        ($this->validateCode)('SAVE20')->assertOk()->assertExactJson(['data' => [
            'valid' => true, 'couponCode' => 'SAVE20', 'discountType' => 'percentage', 'discountAmount' => '500.00',
            'eligibleSubtotal' => '2500.00', 'message' => 'Coupon applied successfully. You saved ৳500.',
        ]]);
    });

    it('applies the maximum discount cap (acceptance 11)', function () {
        Coupon::factory()->create(['code' => 'CAP', 'discount_value' => '20.00', 'maximum_discount_amount' => '300.00']);

        expect(($this->validateCode)('CAP')->json('data.discountAmount'))->toBe('300.00');
    });

    it('describes a fixed-amount coupon as fixed_amount and clamps it to the subtotal (acceptance 12)', function () {
        Coupon::factory()->fixedAmount('9999.00')->create(['code' => 'BIG']);

        ($this->validateCode)('BIG')->assertJsonPath('data.discountType', 'fixed_amount')->assertJsonPath('data.discountAmount', '2500.00');
    });

    it('returns byte-identical bodies for a nonexistent, draft, disabled and archived code (acceptance 6, test 8)', function () {
        Coupon::factory()->create(['code' => 'DRAFTED', 'status' => 'DRAFT']);
        Coupon::factory()->create(['code' => 'DISABLED1', 'status' => 'DISABLED']);
        Coupon::factory()->create(['code' => 'ARCHIVED1', 'is_archived' => true]);

        $bodies = collect(['NOSUCH', 'DRAFTED', 'DISABLED1', 'ARCHIVED1'])->map(fn ($c) => ($this->validateCode)($c)->assertOk()->getContent());

        expect($bodies->unique())->toHaveCount(1)
            ->and($bodies->first())->toBe('{"data":{"valid":false,"message":"Invalid coupon code."}}');
    });

    it('is a 200 { valid: false } for every rejection, never an HTTP error (§8.22)', function () {
        Coupon::factory()->create(['code' => 'LATER', 'starts_at' => now()->addDay(), 'expires_at' => now()->addWeek()]);
        Coupon::factory()->create(['code' => 'GONE', 'starts_at' => now()->subWeek(), 'expires_at' => now()->subDay()]);
        Coupon::factory()->create(['code' => 'MIN', 'minimum_order_amount' => '10000.00']);

        ($this->validateCode)('LATER')->assertOk()->assertJsonPath('data.message', 'This coupon is not active yet.');
        ($this->validateCode)('GONE')->assertOk()->assertJsonPath('data.message', 'This coupon has expired.');
        ($this->validateCode)('MIN')->assertOk()->assertJsonPath('data.message', 'This coupon requires a minimum order of ৳10000.');
    });

    it('reports an expired coupon that is also below the minimum as expired (acceptance 8)', function () {
        Coupon::factory()->create(['code' => 'BOTH', 'starts_at' => now()->subWeek(), 'expires_at' => now()->subDay(), 'minimum_order_amount' => '99999.00']);

        ($this->validateCode)('BOTH')->assertJsonPath('data.message', 'This coupon has expired.');
    });

    it('tells a guest that a registered-only coupon needs an account (acceptance 10)', function () {
        Coupon::factory()->create(['code' => 'MEMBER', 'customer_eligibility' => CustomerEligibility::REGISTERED_CUSTOMERS_ONLY]);

        ($this->validateCode)('MEMBER')->assertJsonPath('data.message', 'This coupon is available only to registered customers.');
    });

    it('accepts a registered customer on a registered-only coupon, keyed by the signed-in customer', function () {
        Coupon::factory()->create(['code' => 'MEMBER', 'customer_eligibility' => CustomerEligibility::REGISTERED_CUSTOMERS_ONLY]);
        $customer = Customer::factory()->registered()->create();
        $user = User::factory()->create(['role' => 'CUSTOMER', 'user_identifier' => null, 'phone_number' => $customer->phone_number, 'customer_id' => $customer->id]);

        $this->actingAs($user, 'customer')->postJson('/api/coupons/validate', ['code' => 'MEMBER'])->assertOk()->assertJsonPath('data.valid', true);
    });

    it('applies the per-customer limit to a signed-in customer', function () {
        $coupon = Coupon::factory()->create(['code' => 'ONCE', 'per_customer_limit' => 1]);
        $customer = Customer::factory()->registered()->create();
        $user = User::factory()->create(['role' => 'CUSTOMER', 'user_identifier' => null, 'phone_number' => $customer->phone_number, 'customer_id' => $customer->id]);
        CouponUsage::factory()->create(['coupon_id' => $coupon->id, 'order_id' => \App\Models\Order::factory()->create(['customer_id' => $customer->id])->id, 'customer_id' => $customer->id]);

        $this->actingAs($user, 'customer')->postJson('/api/coupons/validate', ['code' => 'ONCE'])->assertJsonPath('data.message', 'You have already used this coupon.');
    });

    it('creates no usage row and does not change the counter (acceptance 14, test 14)', function () {
        $coupon = Coupon::factory()->create(['code' => 'LOOK', 'usage_limit' => 5]);

        ($this->validateCode)('LOOK')->assertJsonPath('data.valid', true);
        ($this->validateCode)('LOOK')->assertJsonPath('data.valid', true);

        expect(CouponUsage::query()->count())->toBe(0)->and($coupon->refresh()->usage_count)->toBe(0);
    });

    it('normalizes the typed code on the server', function () {
        Coupon::factory()->create(['code' => 'SAVE20']);

        ($this->validateCode)('  save20 ')->assertJsonPath('data.valid', true)->assertJsonPath('data.couponCode', 'SAVE20');
    });

    it('rejects client-supplied economics and a client clock with a 400 (acceptance 15, tests 15-16)', function () {
        Coupon::factory()->create(['code' => 'SAVE20']);

        foreach ([['discountAmount' => '2000.00'], ['subtotal' => '1.00'], ['total' => '1.00'], ['now' => '2020-01-01 00:00:00'], ['lines' => [['variant_id' => 'x']]]] as $extra) {
            ($this->validateCode)('SAVE20', $extra)->assertStatus(400)->assertJsonPath('error.code', 'VALIDATION_ERROR');
        }
    });

    it('requires a code', function () {
        $this->asGuest($this->cookie)->postJson('/api/coupons/validate', [])->assertStatus(400);
        $this->asGuest($this->cookie)->postJson('/api/coupons/validate', ['code' => str_repeat('A', 65)])->assertStatus(400);
    });

    it('prices the discount from the server cart, so changing the cart changes it', function () {
        Coupon::factory()->create(['code' => 'SAVE20', 'discount_value' => '20.00']);
        $this->asGuest($this->cookie)->patchJson("/api/cart/items/{$this->variant->id}", ['quantity' => 1]);

        ($this->validateCode)('SAVE20')->assertJsonPath('data.eligibleSubtotal', '1250.00')->assertJsonPath('data.discountAmount', '250.00');
    });

    it('never reveals the coupon id, remaining uses or an internal reason', function () {
        Coupon::factory()->create(['code' => 'SAVE20', 'usage_limit' => 9]);

        $body = ($this->validateCode)('SAVE20')->getContent();

        expect($body)->not->toContain('usage')->not->toContain('"id"')->not->toContain('coupon_id');
    });

    it('is not cached', function () {
        ($this->validateCode)('SAVE20')->assertHeader('Cache-Control', 'no-store, private');
    });

    it('answers 429 over the limit, and not before it (acceptance 24, test 22)', function () {
        // The test client keeps no session between calls, so the per-IP budget is the one that counts here.
        config(['frabrilike.rate_limits.coupon-validate.max' => 3, 'frabrilike.rate_limits.coupon-validate.ip_max' => 3]);
        Cache::flush();

        foreach (range(1, 3) as $_) {
            ($this->validateCode)('GUESS')->assertOk();
        }
        ($this->validateCode)('GUESS')->assertStatus(429)->assertJsonPath('error.code', 'RATE_LIMITED');
    });
});

describe('the cart page', function () {
    it('applies a valid coupon, keeps only its code, and shows the discount computed by the server', function () {
        Coupon::factory()->create(['code' => 'SAVE20', 'discount_value' => '20.00']);

        $this->asGuest($this->cookie)->postJson('/api/cart/coupon', ['code' => 'save20'])->assertOk()->assertJsonPath('data.valid', true);

        $page = $this->asGuest($this->cookie)->get('/cart')->assertOk();
        $page->assertSee('SAVE20', false)->assertSee('৳ 500.00', false)->assertSee('৳ 2,000.00', false)->assertSee('data-discount', false);
        expect(session('cart_coupon_code'))->toBe('SAVE20')
            ->and(CouponUsage::query()->count())->toBe(0);
    });

    it('does not keep an invalid code, and says so on a plain form post', function () {
        $this->asGuest($this->cookie)->postJson('/api/cart/coupon', ['code' => 'NOPE'])->assertOk()->assertJsonPath('data.valid', false);
        expect(session('cart_coupon_code'))->toBeNull();

        $this->asGuest($this->cookie)->post('/cart/coupon', ['code' => 'NOPE'])->assertRedirect('/cart')->assertSessionHas('coupon_error', 'Invalid coupon code.');
    });

    it('removes the coupon and returns to the pre-coupon total', function () {
        Coupon::factory()->create(['code' => 'SAVE20', 'discount_value' => '20.00']);
        $this->asGuest($this->cookie)->postJson('/api/cart/coupon', ['code' => 'SAVE20']);

        $this->asGuest($this->cookie)->deleteJson('/api/cart/coupon')->assertOk();

        $this->asGuest($this->cookie)->get('/cart')->assertDontSee('data-discount', false);
        expect(session('cart_coupon_code'))->toBeNull();
    });

    it('re-prices the discount when the cart changes, from the server each time', function () {
        Coupon::factory()->create(['code' => 'SAVE20', 'discount_value' => '20.00']);
        $this->asGuest($this->cookie)->postJson('/api/cart/coupon', ['code' => 'SAVE20']);
        $this->asGuest($this->cookie)->patchJson("/api/cart/items/{$this->variant->id}", ['quantity' => 1]);

        $this->asGuest($this->cookie)->get('/cart')->assertSee('৳ 250.00', false)->assertSee('৳ 1,000.00', false);
    });

    it('drops a coupon that stopped being valid and tells the visitor why', function () {
        $coupon = Coupon::factory()->create(['code' => 'SAVE20']);
        $this->asGuest($this->cookie)->postJson('/api/cart/coupon', ['code' => 'SAVE20']);
        $coupon->update(['status' => 'DISABLED']);

        $this->asGuest($this->cookie)->get('/cart')->assertDontSee('data-discount', false)->assertSee('Invalid coupon code.', false);
        expect(session('cart_coupon_code'))->toBeNull();
    });

    it('replaces the first coupon when a second one is applied (§8.17)', function () {
        Coupon::factory()->create(['code' => 'ONE', 'discount_value' => '10.00']);
        Coupon::factory()->create(['code' => 'TWO', 'discount_value' => '20.00']);
        $this->asGuest($this->cookie)->postJson('/api/cart/coupon', ['code' => 'ONE']);
        $this->asGuest($this->cookie)->postJson('/api/cart/coupon', ['code' => 'TWO']);

        $page = $this->asGuest($this->cookie)->get('/cart');

        $page->assertSee('Discount (TWO)', false)->assertDontSee('Discount (ONE)', false)->assertSee('৳ 500.00', false);
    });

    it('rejects extra fields on the apply route as well', function () {
        $this->asGuest($this->cookie)->postJson('/api/cart/coupon', ['code' => 'SAVE20', 'discountAmount' => '1'])->assertStatus(400);
    });

    it('offers the coupon box, with a 44px field and button, only when the cart has items', function () {
        $page = $this->asGuest($this->cookie)->get('/cart')->assertOk();
        $page->assertSee('Discount / Coupon', false)->assertSee('Apply', false)->assertSee('min-h-11', false);

        $this->asGuest($this->cookie)->deleteJson('/api/cart');
        $this->asGuest($this->cookie)->get('/cart')->assertDontSee('Discount / Coupon', false); // nothing to discount yet
    });
});
