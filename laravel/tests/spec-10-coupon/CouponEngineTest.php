<?php

use App\Enums\CouponStatus;
use App\Enums\CustomerEligibility;
use App\Enums\DiscountType;
use App\Models\Coupon;
use App\Models\CouponUsage;
use App\Models\Customer;
use App\Models\Order;
use App\Services\Coupons\CouponCalculator;
use App\Services\Coupons\CouponValidationInput;
use App\Services\Coupons\CouponValidator;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;

/*
| Spec 10 engine tests 1-11 and 16-17 (port of the legacy validateCoupon/couponCalculation cases): the seven ordered checks
| of 10-coupon §8.6, the calculation chain of §8.14, the §8.22 messages, and code normalisation. The engine is the only
| coupon validator, so these run the real CouponValidator against the real database.
*/

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->now = CarbonImmutable::parse('2026-12-10 06:00:00', 'UTC');
    $this->validator = app(CouponValidator::class);
});

/** @return list<array<string, string|int>> */
function cartLines(string ...$lineTotals): array
{
    return array_map(fn (string $t) => [
        'variant_id' => fake()->uuid(), 'product_id' => fake()->uuid(), 'category_id' => fake()->uuid(),
        'quantity' => 1, 'unit_price' => $t, 'line_total' => $t,
    ], $lineTotals);
}

function check(object $test, string $code, array $lines, ?string $customerId = null, bool $registered = false): array
{
    $r = $test->validator->validate(new CouponValidationInput($code, $lines, $customerId, $registered, $test->now));

    return ['valid' => $r->valid, 'message' => $r->message, 'discount' => $r->discountAmount, 'eligible' => $r->eligibleSubtotal, 'r' => $r];
}

function coupon(object $test, array $state = []): Coupon
{
    return Coupon::factory()->create($state + [
        'starts_at' => $test->now->subDay(), 'expires_at' => $test->now->addMonth(),
    ]);
}

describe('calculation chain (§8.14, tests 1-3, 5)', function () {
    it('takes a percentage of the eligible subtotal: 20% of 2,500 is 500', function () {
        coupon($this, ['code' => 'P20', 'discount_value' => '20.00']);

        expect(check($this, 'P20', cartLines('2500.00')))->toMatchArray(['valid' => true, 'discount' => '500.00', 'eligible' => '2500.00']);
    });

    it('caps a percentage discount at the maximum: 20% of 2,500 capped at 300 is 300', function () {
        coupon($this, ['code' => 'CAP', 'discount_value' => '20.00', 'maximum_discount_amount' => '300.00']);

        expect(check($this, 'CAP', cartLines('2500.00'))['discount'])->toBe('300.00');
    });

    it('applies the cap exactly at the boundary and not below it', function () {
        coupon($this, ['code' => 'CAP', 'discount_value' => '10.00', 'maximum_discount_amount' => '300.00']);

        expect(check($this, 'CAP', cartLines('3000.00'))['discount'])->toBe('300.00')   // exactly the cap
            ->and(check($this, 'CAP', cartLines('3010.00'))['discount'])->toBe('300.00') // above it
            ->and(check($this, 'CAP', cartLines('2990.00'))['discount'])->toBe('299.00'); // below it
    });

    it('rounds half-up to two decimals: 7.5% of 1,333 is 99.98 (99.975)', function () {
        coupon($this, ['code' => 'ODD', 'discount_value' => '7.50']);

        expect(check($this, 'ODD', cartLines('1333.00'))['discount'])->toBe('99.98');
    });

    it('rounds the discount once and never the total: 33.33% of 100.01 is 33.33', function () {
        coupon($this, ['code' => 'THIRD', 'discount_value' => '33.33']);

        expect(check($this, 'THIRD', cartLines('100.01'))['discount'])->toBe('33.33'); // 33.3333... rounds down
    });

    it('takes a fixed amount off, and never more than the eligible subtotal (500 off 200 is 200)', function () {
        coupon($this, ['code' => 'FIX', 'discount_type' => DiscountType::FIXED_AMOUNT, 'discount_value' => '500.00']);

        expect(check($this, 'FIX', cartLines('200.00')))->toMatchArray(['valid' => true, 'discount' => '200.00'])
            ->and(check($this, 'FIX', cartLines('1200.00'))['discount'])->toBe('500.00');
    });

    it('sums every line into the eligible subtotal', function () {
        coupon($this, ['code' => 'SUM', 'discount_value' => '10.00']);

        expect(check($this, 'SUM', cartLines('199.99', '300.01', '500.00')))->toMatchArray(['eligible' => '1000.00', 'discount' => '100.00']);
    });

    it('is a function of the lines only: shipping is not an input, so it can never change the discount (§8.14c)', function () {
        $params = (new ReflectionMethod(CouponCalculator::class, 'discount'))->getParameters();

        expect(collect($params)->pluck('name')->all())->toBe(['type', 'value', 'maximum', 'eligibleSubtotal']);
        // The same cart priced twice (shipping would be added by checkout after this) gives the identical discount.
        coupon($this, ['code' => 'SHIP', 'discount_value' => '15.00']);
        expect(check($this, 'SHIP', cartLines('1000.00'))['discount'])->toBe(check($this, 'SHIP', cartLines('1000.00'))['discount'])->toBe('150.00');
    });

    it('never produces a negative or oversized discount', function () {
        expect(CouponCalculator::discount(DiscountType::PERCENTAGE, '100.00', null, '0.00'))->toBe('0.00')
            ->and(CouponCalculator::discount(DiscountType::PERCENTAGE, '100.00', null, '80.00'))->toBe('80.00')
            ->and(CouponCalculator::discount(DiscountType::FIXED_AMOUNT, '5.00', null, '0.00'))->toBe('0.00');
    });

    it('uses the success message of §8.22 with the amount saved', function () {
        coupon($this, ['code' => 'MSG', 'discount_value' => '20.00']);

        expect(check($this, 'MSG', cartLines('2500.00'))['message'])->toBe('Coupon applied successfully. You saved ৳500.')
            ->and(CouponCalculator::display('99.98'))->toBe('99.98');
    });
});

describe('minimum order (§8.10, test 4)', function () {
    it('passes exactly at the minimum and fails one taka below with the exact message', function () {
        coupon($this, ['code' => 'MIN', 'minimum_order_amount' => '1000.00']);

        expect(check($this, 'MIN', cartLines('1000.00'))['valid'])->toBeTrue()
            ->and(check($this, 'MIN', cartLines('999.00')))->toMatchArray(['valid' => false, 'message' => 'This coupon requires a minimum order of ৳1000.']);
    });

    it('measures the minimum against the eligible subtotal, not shipping', function () {
        coupon($this, ['code' => 'MIN', 'minimum_order_amount' => '1000.00']);

        expect(check($this, 'MIN', cartLines('600.00', '399.99'))['valid'])->toBeFalse();
    });
});

describe('validation order (§8.6, test 6)', function () {
    it('returns the expired message, not the minimum-order one, when both fail', function () {
        coupon($this, ['code' => 'A', 'expires_at' => $this->now->subHour(), 'starts_at' => $this->now->subDay(), 'minimum_order_amount' => '5000.00']);

        expect(check($this, 'A', cartLines('100.00'))['message'])->toBe('This coupon has expired.');
    });

    it('returns the generic message, not the expired one, for a disabled expired coupon', function () {
        coupon($this, ['code' => 'B', 'status' => CouponStatus::DISABLED, 'starts_at' => $this->now->subDay(), 'expires_at' => $this->now->subHour()]);

        expect(check($this, 'B', cartLines('100.00'))['message'])->toBe('Invalid coupon code.');
    });

    it('returns the usage-limit message, not the minimum-order one, when both fail', function () {
        $c = coupon($this, ['code' => 'C', 'usage_limit' => 1, 'minimum_order_amount' => '5000.00']);
        Coupon::query()->whereKey($c->id)->update(['usage_count' => 1]);

        expect(check($this, 'C', cartLines('100.00'))['message'])->toBe('This coupon has reached its usage limit.');
    });

    it('returns the already-used message before the registered-only message', function () {
        $customer = Customer::factory()->registered()->create();
        $c = coupon($this, ['code' => 'D', 'per_customer_limit' => 1, 'customer_eligibility' => CustomerEligibility::REGISTERED_CUSTOMERS_ONLY]);
        CouponUsage::factory()->create(['coupon_id' => $c->id, 'order_id' => Order::factory()->create(['customer_id' => $customer->id])->id, 'customer_id' => $customer->id]);

        // A guest that is somehow the same customer reference: step 4 comes before step 5.
        expect(check($this, 'D', cartLines('100.00'), $customer->id, registered: false)['message'])->toBe('You have already used this coupon.');
    });

    it('returns the not-active-yet message before the minimum-order one', function () {
        coupon($this, ['code' => 'E', 'starts_at' => $this->now->addDay(), 'expires_at' => $this->now->addMonth(), 'minimum_order_amount' => '5000.00']);

        expect(check($this, 'E', cartLines('100.00'))['message'])->toBe('This coupon is not active yet.');
    });
});

describe('lifecycle (§8.6, §8.9, tests 7-8)', function () {
    it('treats a nonexistent, DRAFT, DISABLED and archived coupon identically as invalid', function () {
        coupon($this, ['code' => 'DRAFT1', 'status' => CouponStatus::DRAFT]);
        coupon($this, ['code' => 'OFF1', 'status' => CouponStatus::DISABLED]);
        coupon($this, ['code' => 'OLD1', 'is_archived' => true]); // status ACTIVE, but archived behaves as DISABLED

        $messages = collect(['NOPE', 'DRAFT1', 'OFF1', 'OLD1'])->map(fn ($code) => check($this, $code, cartLines('100.00')))->all();

        foreach ($messages as $m) {
            expect($m)->toMatchArray(['valid' => false, 'message' => 'Invalid coupon code.']);
        }
    });

    it('rejects a coupon before its start and after its end, on the server clock', function () {
        coupon($this, ['code' => 'LATER', 'starts_at' => $this->now->addMinute(), 'expires_at' => $this->now->addDays(2)]);
        coupon($this, ['code' => 'GONE', 'starts_at' => $this->now->subDays(2), 'expires_at' => $this->now->subSecond()]);

        expect(check($this, 'LATER', cartLines('100.00'))['message'])->toBe('This coupon is not active yet.')
            ->and(check($this, 'GONE', cartLines('100.00'))['message'])->toBe('This coupon has expired.');
    });

    it('accepts a coupon on the very second it starts and the very second it ends', function () {
        coupon($this, ['code' => 'EDGE', 'starts_at' => $this->now, 'expires_at' => $this->now->addDay()]);
        $atEnd = new CouponValidationInput('EDGE', cartLines('100.00'), null, false, $this->now->addDay());

        expect(check($this, 'EDGE', cartLines('100.00'))['valid'])->toBeTrue()
            ->and($this->validator->validate($atEnd)->valid)->toBeTrue();
    });

    it('never stores EXPIRED: an expired coupon is still ACTIVE in the database', function () {
        $c = coupon($this, ['code' => 'GONE', 'starts_at' => $this->now->subDays(2), 'expires_at' => $this->now->subDay()]);

        expect(Coupon::query()->find($c->id)->status)->toBe(CouponStatus::ACTIVE)
            ->and($c->refresh()->displayStatus($this->now))->toBe('EXPIRED')
            ->and(array_map(fn ($case) => $case->value, CouponStatus::cases()))->toBe(['DRAFT', 'ACTIVE', 'DISABLED']);
    });

    it('computes the display status from the stored status and the clock', function () {
        $c = coupon($this, ['starts_at' => $this->now->addDay(), 'expires_at' => $this->now->addDays(5)]);

        expect($c->displayStatus($this->now))->toBe('SCHEDULED')
            ->and($c->displayStatus($this->now->addDays(2)))->toBe('ACTIVE')
            ->and($c->displayStatus($this->now->addDays(6)))->toBe('EXPIRED')
            ->and(coupon($this, ['status' => CouponStatus::DRAFT])->displayStatus($this->now))->toBe('DRAFT')
            ->and(coupon($this, ['status' => CouponStatus::DISABLED])->displayStatus($this->now))->toBe('DISABLED')
            ->and(coupon($this, ['is_archived' => true, 'status' => CouponStatus::DISABLED])->displayStatus($this->now))->toBe('ARCHIVED');
    });
});

describe('customers and limits (§8.8, §8.13, tests 9-11)', function () {
    it('lets a guest use an ALL_CUSTOMERS coupon', function () {
        coupon($this, ['code' => 'ALL']);

        expect(check($this, 'ALL', cartLines('100.00'), null, false)['valid'])->toBeTrue();
    });

    it('rejects a guest on a registered-only coupon with the specific message, and accepts a registered customer', function () {
        coupon($this, ['code' => 'REG', 'customer_eligibility' => CustomerEligibility::REGISTERED_CUSTOMERS_ONLY]);
        $customer = Customer::factory()->registered()->create();

        expect(check($this, 'REG', cartLines('100.00'), null, false)['message'])->toBe('This coupon is available only to registered customers.')
            ->and(check($this, 'REG', cartLines('100.00'), $customer->id, true)['valid'])->toBeTrue();
    });

    it('blocks the next attempt once the total usage limit is reached', function () {
        $c = coupon($this, ['code' => 'ONE', 'usage_limit' => 2]);
        Coupon::query()->whereKey($c->id)->update(['usage_count' => 1]);
        expect(check($this, 'ONE', cartLines('100.00'))['valid'])->toBeTrue();

        Coupon::query()->whereKey($c->id)->update(['usage_count' => 2]);
        expect(check($this, 'ONE', cartLines('100.00'))['message'])->toBe('This coupon has reached its usage limit.');
    });

    it('enforces the per-customer limit by customer id, for registered customers and for guests (phone reference)', function () {
        $c = coupon($this, ['code' => 'PER', 'per_customer_limit' => 1]);
        $registered = Customer::factory()->registered()->create();
        $guest = Customer::factory()->create();
        $other = Customer::factory()->create(); // a different guest phone
        foreach ([$registered, $guest] as $customer) {
            CouponUsage::factory()->create(['coupon_id' => $c->id, 'order_id' => Order::factory()->create(['customer_id' => $customer->id])->id, 'customer_id' => $customer->id]);
        }

        expect(check($this, 'PER', cartLines('100.00'), $registered->id, true)['message'])->toBe('You have already used this coupon.')
            ->and(check($this, 'PER', cartLines('100.00'), $guest->id, false)['message'])->toBe('You have already used this coupon.')
            ->and(check($this, 'PER', cartLines('100.00'), $other->id, false)['valid'])->toBeTrue(); // the residual risk §8.28 accepts
    });

    it('skips the per-customer check when a guest has no customer reference yet (enforced at order creation)', function () {
        $c = coupon($this, ['code' => 'PER', 'per_customer_limit' => 1]);
        $customer = Customer::factory()->create();
        CouponUsage::factory()->create(['coupon_id' => $c->id, 'order_id' => Order::factory()->create(['customer_id' => $customer->id])->id, 'customer_id' => $customer->id]);

        expect(check($this, 'PER', cartLines('100.00'), null, false)['valid'])->toBeTrue();
    });
});

describe('code normalisation (§8.4a, test 17)', function () {
    it('resolves save20, " SAVE20 " and Save20 to the same coupon', function () {
        coupon($this, ['code' => 'SAVE20']);

        foreach (['save20', ' SAVE20 ', 'Save20', "\tsave20\n"] as $typed) {
            expect(check($this, $typed, cartLines('100.00'))['valid'])->toBeTrue($typed);
        }
    });

    it('treats an empty or blank code as invalid', function () {
        expect(check($this, '', cartLines('100.00'))['message'])->toBe('Invalid coupon code.')
            ->and(check($this, "   ", cartLines('100.00'))['message'])->toBe('Invalid coupon code.');
    });

    it('normalizes the way the database column does', function () {
        expect(CouponValidator::normalize("  Save20 \n"))->toBe('SAVE20');
    });
});

describe('empty cart (spec 10 open question 5)', function () {
    it('gives a zero discount with no minimum, and the minimum-order message with one', function () {
        coupon($this, ['code' => 'FREE']);
        coupon($this, ['code' => 'MINC', 'minimum_order_amount' => '500.00']);

        expect(check($this, 'FREE', []))->toMatchArray(['valid' => true, 'discount' => '0.00'])
            ->and(check($this, 'MINC', [])['message'])->toBe('This coupon requires a minimum order of ৳500.');
    });
});
