<?php

use App\Enums\ShippingStrategy;
use App\Models\Coupon;
use App\Models\Customer;
use App\Models\ShippingRate;
use App\Models\ShippingZone;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\CartHelpers;
use Tests\Support\StorefrontHelpers;

/*
| Spec 21 public side over HTTP (port of the legacy shipping.api.test.ts quote and checkout/validate cases, and of
| shipping.limits.api.test.ts). The cart is the server-side cart, so a request names a district and never a price.
| Tests 3, 4 and 6, acceptance 1, 2, 4, 5, 7, 8.
*/

uses(RefreshDatabase::class, StorefrontHelpers::class, CartHelpers::class);

beforeEach(function () {
    $this->resetStorefrontState();
    $this->variant = $this->makeProduct(['base_price' => '1250.00'], 20)->variants->first();
    $this->cookie = $this->newGuest();
    $this->addTo($this->cookie, $this->variant->id, 2); // a 2,500.00 cart
    $this->delivery = ['district' => 'Dhaka', 'areaUnitType' => 'THANA'];
    $this->price = fn (array $body = []) => $this->asGuest($this->cookie)->postJson('/api/checkout/validate', $body + ['delivery' => $this->delivery]);
});

function setZoneRate(string $zoneCode, ShippingStrategy $strategy, string $flat, ?string $freeOver = null): void
{
    ShippingRate::query()->create([
        'zone_id' => ShippingZone::query()->where('code', $zoneCode)->value('id'),
        'strategy' => $strategy, 'flat_amount' => $flat, 'free_over_amount' => $freeOver,
        'effective_from' => CarbonImmutable::now()->subSecond(),
    ]);
}

describe('GET /api/shipping/quote', function () {
    it('returns the zone name and amount for a metropolitan Dhaka address, without the internal zone code', function () {
        $this->getJson('/api/shipping/quote?district=Dhaka&areaUnitType=THANA')->assertOk()->assertExactJson(['data' => [
            'zoneName' => 'Inside Dhaka', 'amount' => '60.00', 'freeShippingApplied' => false, 'freeShippingRemaining' => null,
        ]]);
    });

    it('derives metropolitan from areaUnitType on the server (UPAZILA gets the suburb rate)', function () {
        $this->getJson('/api/shipping/quote?district=Dhaka&areaUnitType=UPAZILA')->assertOk()
            ->assertJsonPath('data.zoneName', 'Dhaka Suburbs')->assertJsonPath('data.amount', '100.00');
    });

    it('charges the default zone for a district nobody mapped, never zero (acceptance 2)', function () {
        $this->getJson('/api/shipping/quote?district=Sylhet&areaUnitType=UPAZILA')->assertOk()->assertJsonPath('data.amount', '120.00');
    });

    it('reads the visitor\'s cart for a free-over-threshold zone (test 2)', function () {
        setZoneRate('OUTSIDE_DHAKA', ShippingStrategy::FREE_OVER_THRESHOLD, '120.00', '3000.00');

        $this->asGuest($this->cookie)->getJson('/api/shipping/quote?district=Sylhet&areaUnitType=UPAZILA')
            ->assertJsonPath('data.amount', '120.00')->assertJsonPath('data.freeShippingRemaining', '500.00');
    });

    it('rejects an unknown areaUnitType, a client-supplied isMetropolitan and a shipping amount', function () {
        $this->getJson('/api/shipping/quote?district=Dhaka&areaUnitType=WARD')->assertStatus(400)->assertJsonPath('error.code', 'VALIDATION_ERROR');
        $this->getJson('/api/shipping/quote?district=Dhaka&areaUnitType=THANA&isMetropolitan=1')->assertStatus(400);
        $this->getJson('/api/shipping/quote?district=Dhaka&areaUnitType=THANA&shipping_amount=0')->assertStatus(400);
        $this->getJson('/api/shipping/quote?areaUnitType=THANA')->assertStatus(400);
    });

    it('writes no unmatched-district row for an anonymous quote', function () {
        $this->getJson('/api/shipping/quote?district=Atlantis&areaUnitType=UPAZILA')->assertOk();

        expect(DB::table('shipping_unmatched_districts')->count())->toBe(0);
    });
});

describe('POST /api/checkout/validate', function () {
    it('prices a guest on the submitted district: subtotal, shipping and total from the server (acceptance 1, 3)', function () {
        ($this->price)()->assertOk()->assertExactJson(['data' => [
            'currency' => 'BDT', 'subtotal' => '2500.00', 'discountAmount' => '0.00', 'shippingAmount' => '60.00', 'totalAmount' => '2560.00',
            'appliedCoupon' => null, 'couponMessage' => null,
            'shipping' => ['zoneName' => 'Inside Dhaka', 'freeShippingApplied' => false, 'freeShippingRemaining' => null],
        ]]);

        ($this->price)(['delivery' => ['district' => 'Dhaka', 'areaUnitType' => 'UPAZILA']])->assertJsonPath('data.shippingAmount', '100.00')->assertJsonPath('data.totalAmount', '2600.00');
    });

    it('needs a district for a guest and a non-empty cart', function () {
        $this->asGuest($this->cookie)->postJson('/api/checkout/validate', [])->assertStatus(400)->assertJsonPath('error.details.0.field', 'delivery');
        $this->defaultCookies = []; // a visitor with no cart at all
        $this->postJson('/api/checkout/validate', ['delivery' => $this->delivery])->assertStatus(400)->assertJsonPath('error.details.0.field', 'cart');
    });

    it('applies the discount first, then adds shipping: a coupon never reduces shipping (acceptance 4, test 3)', function () {
        Coupon::factory()->create(['code' => 'SAVE20', 'discount_value' => '20.00']);

        ($this->price)(['couponCode' => 'SAVE20'])->assertOk()
            ->assertJsonPath('data.discountAmount', '500.00')->assertJsonPath('data.shippingAmount', '60.00')->assertJsonPath('data.totalAmount', '2060.00')
            ->assertJsonPath('data.appliedCoupon', ['code' => 'SAVE20', 'discountAmount' => '500.00']);
    });

    it('rejects a coupon that would qualify only once shipping is added: the minimum excludes shipping (acceptance 5, test 4)', function () {
        // 2,500.00 of goods + 60.00 shipping = 2,560.00 would clear a 2,550.00 minimum; the goods alone do not.
        Coupon::factory()->create(['code' => 'MIN2550', 'minimum_order_amount' => '2550.00']);

        ($this->price)(['couponCode' => 'MIN2550'])->assertOk()
            ->assertJsonPath('data.appliedCoupon', null)->assertJsonPath('data.discountAmount', '0.00')->assertJsonPath('data.totalAmount', '2560.00')
            ->assertJsonPath('data.couponMessage', 'This coupon requires a minimum order of ৳2550.');
    });

    it('evaluates the free-shipping threshold on the post-discount subtotal (spec 21 open question 3)', function () {
        setZoneRate('INSIDE_DHAKA', ShippingStrategy::FREE_OVER_THRESHOLD, '60.00', '2200.00');
        Coupon::factory()->create(['code' => 'SAVE20', 'discount_value' => '20.00']);

        // 2,500.00 clears 2,200.00, so shipping is free.
        ($this->price)()->assertJsonPath('data.shippingAmount', '0.00')->assertJsonPath('data.shipping.freeShippingApplied', true);
        // After the 500.00 discount it is 2,000.00: shipping is charged and the hint says how much more.
        ($this->price)(['couponCode' => 'SAVE20'])->assertJsonPath('data.shippingAmount', '60.00')
            ->assertJsonPath('data.shipping.freeShippingRemaining', '200.00')->assertJsonPath('data.totalAmount', '2060.00');
    });

    it('uses the coupon applied on the cart page when the body names none, and an explicit code wins', function () {
        Coupon::factory()->create(['code' => 'SAVE20', 'discount_value' => '20.00']);
        Coupon::factory()->create(['code' => 'TENOFF', 'discount_value' => '10.00']);

        $this->asGuest($this->cookie)->withSession(['cart_coupon_code' => 'SAVE20'])->postJson('/api/checkout/validate', ['delivery' => $this->delivery])
            ->assertJsonPath('data.discountAmount', '500.00');
        $this->asGuest($this->cookie)->withSession(['cart_coupon_code' => 'SAVE20'])->postJson('/api/checkout/validate', ['delivery' => $this->delivery, 'couponCode' => 'TENOFF'])
            ->assertJsonPath('data.discountAmount', '250.00');
    });

    it('prices a registered customer on their saved profile address, not on what the body says', function () {
        $customer = Customer::factory()->registered()->create(['district' => 'Sylhet', 'area_unit_type' => 'UPAZILA']);
        $user = User::factory()->create(['role' => 'CUSTOMER', 'user_identifier' => null, 'phone_number' => $customer->phone_number, 'customer_id' => $customer->id]);

        // A signed-in customer shops with their own cart (a guest cart is merged at login, spec 09).
        $this->defaultCookies = [];
        $this->actingAs($user, 'customer')->postJson('/api/cart/items', ['variant_id' => $this->variant->id, 'quantity' => 2])->assertSuccessful();

        $this->postJson('/api/checkout/validate', ['delivery' => $this->delivery]) // a Dhaka metro claim is ignored
            ->assertOk()->assertJsonPath('data.shipping.zoneName', 'Outside Dhaka')->assertJsonPath('data.shippingAmount', '120.00');
    });

    it('rejects a client-supplied shipping, subtotal or total field instead of overriding it (test 6, acceptance 7)', function () {
        foreach (['shipping', 'shipping_amount', 'shippingAmount', 'subtotal', 'total', 'totalAmount', 'discountAmount'] as $field) {
            ($this->price)([$field => '0'])->assertStatus(400)->assertJsonPath('error.code', 'VALIDATION_ERROR');
        }
        ($this->price)(['delivery' => $this->delivery + ['isMetropolitan' => true]])->assertStatus(400);
        ($this->price)(['delivery' => ['district' => 'Dhaka', 'areaUnitType' => 'WARD']])->assertStatus(400);
    });

    it('writes no unmatched-district row for a preview', function () {
        ($this->price)(['delivery' => ['district' => 'Atlantis', 'areaUnitType' => 'UPAZILA']])->assertOk()->assertJsonPath('data.shippingAmount', '120.00');

        expect(DB::table('shipping_unmatched_districts')->count())->toBe(0);
    });

    it('is never cached', function () {
        expect(($this->price)()->headers->get('Cache-Control'))->toContain('no-store')->toContain('private');
    });
});

describe('limits (port of shipping.limits.api.test.ts)', function () {
    it('puts a coupon code on the preview under the coupon-validate limiter, and not a request without one', function () {
        config(['frabrilike.rate_limits.coupon-validate.max' => 3, 'frabrilike.rate_limits.coupon-validate.ip_max' => 3]);
        // The body is a code guess: the first three reach the engine, the fourth is limited.
        for ($i = 0; $i < 3; $i++) {
            expect(($this->price)(['couponCode' => 'GUESS'.$i])->status())->not->toBe(429);
        }
        ($this->price)(['couponCode' => 'GUESS9'])->assertStatus(429)->assertJsonPath('error.code', 'RATE_LIMITED');

        // No code: the same visitor is not touched by that limiter.
        ($this->price)()->assertOk();
    });
});
