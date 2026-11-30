<?php

use App\Models\Coupon;
use App\Models\CouponUsage;
use App\Models\Customer;
use App\Models\Order;
use App\Services\Coupons\CouponService;
use App\Services\Coupons\UsageResult;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\RawSql;

/*
| Spec 10 tests 10-11 and 17-18 at the database level: recordCouponUsage (10-coupon §8.25), the structural guarantees
| (one usage per order, ON DELETE RESTRICT, the unique normalized code, the fixed-amount CHECK). The two-process races
| are in CouponConcurrencyTest.
*/

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->service = app(CouponService::class);
    $this->customer = Customer::factory()->registered()->create();
});

/** Runs recordCouponUsage inside a transaction, as order creation (spec 11) will. */
function redeem(object $test, Coupon $coupon, ?Customer $customer = null, ?int $perCustomer = null, string $discount = '100.00'): UsageResult
{
    $customer ??= $test->customer;
    $order = Order::factory()->create(['customer_id' => $customer->id]);

    return DB::transaction(fn () => $test->service->recordCouponUsage($coupon->id, $order->id, $customer->id, $discount, $perCustomer));
}

describe('recordCouponUsage (§8.25)', function () {
    it('increments the counter and writes one usage row', function () {
        $coupon = Coupon::factory()->create(['usage_limit' => 5]);

        $result = redeem($this, $coupon, discount: '250.50');

        expect($result->ok)->toBeTrue()
            ->and($coupon->refresh()->usage_count)->toBe(1)
            ->and(CouponUsage::query()->where('coupon_id', $coupon->id)->count())->toBe(1)
            ->and(CouponUsage::query()->first()->discount_amount)->toBe('250.50')
            ->and(CouponUsage::query()->first()->customer_id)->toBe($this->customer->id);
    });

    it('counts without a limit when usage_limit is null', function () {
        $coupon = Coupon::factory()->create(['usage_limit' => null]);

        foreach (range(1, 3) as $_) {
            expect(redeem($this, $coupon, Customer::factory()->create())->ok)->toBeTrue();
        }
        expect($coupon->refresh()->usage_count)->toBe(3);
    });

    it('refuses the redemption past the limit and leaves the counter at the limit (acceptance 17)', function () {
        $coupon = Coupon::factory()->create(['usage_limit' => 1]);
        Coupon::query()->whereKey($coupon->id)->update(['usage_count' => 1]);

        $result = redeem($this, $coupon);

        expect($result->ok)->toBeFalse()->and($result->reason)->toBe('USAGE_LIMIT_REACHED')
            ->and($result->message())->toBe('This coupon has reached its usage limit.')
            ->and($coupon->refresh()->usage_count)->toBe(1)
            ->and(CouponUsage::query()->count())->toBe(0);
    });

    it('stops a customer at the per-customer limit and does not touch the counter', function () {
        $coupon = Coupon::factory()->create(['usage_limit' => 10]);
        expect(redeem($this, $coupon, perCustomer: 1)->ok)->toBeTrue();

        $second = redeem($this, $coupon, perCustomer: 1);

        expect($second->ok)->toBeFalse()->and($second->reason)->toBe('PER_CUSTOMER_LIMIT_REACHED')
            ->and($second->message())->toBe('You have already used this coupon.')
            ->and($coupon->refresh()->usage_count)->toBe(1);
    });

    it('lets a different customer use a per-customer-limited coupon', function () {
        $coupon = Coupon::factory()->create();
        redeem($this, $coupon, perCustomer: 1);

        expect(redeem($this, $coupon, Customer::factory()->create(), 1)->ok)->toBeTrue();
    });

    it('refuses to run outside a transaction, so a usage can never exist without its order', function () {
        // RefreshDatabase wraps each test in one transaction; step out of it to see the guard.
        $coupon = Coupon::factory()->create();
        $order = Order::factory()->create();
        $levels = DB::transactionLevel();
        for ($i = 0; $i < $levels; $i++) {
            DB::rollBack();
        }

        try {
            expect(fn () => $this->service->recordCouponUsage($coupon->id, $order->id, $order->customer_id, '10.00', null))
                ->toThrow(LogicException::class);
        } finally {
            for ($i = 0; $i < $levels; $i++) {
                DB::beginTransaction();
            }
        }
    });

    it('rolls the counter and the usage row back with the caller transaction', function () {
        $coupon = Coupon::factory()->create(['usage_limit' => 3]);
        $order = Order::factory()->create();

        try {
            DB::transaction(function () use ($coupon, $order) {
                $this->service->recordCouponUsage($coupon->id, $order->id, $order->customer_id, '10.00', null);
                throw new RuntimeException('the order failed afterwards');
            });
        } catch (RuntimeException) {
        }

        expect($coupon->refresh()->usage_count)->toBe(0)->and(CouponUsage::query()->count())->toBe(0);
    });

    it('records at most one usage per order', function () {
        $coupon = Coupon::factory()->create();
        $order = Order::factory()->create();
        DB::transaction(fn () => $this->service->recordCouponUsage($coupon->id, $order->id, $order->customer_id, '10.00', null));

        RawSql::assertRejected(
            fn () => RawSql::insertRow('coupon_usages', ['coupon_id' => $coupon->id, 'order_id' => $order->id, 'customer_id' => $order->customer_id, 'discount_amount' => '5.00']),
            RawSql::DUPLICATE_KEY, 'coupon_usages',
        );
    });
});

describe('structure (acceptance 2-4, 19)', function () {
    it('rejects a second code that differs only in case or spaces, at the database', function () {
        Coupon::factory()->create(['code' => 'SAVE20']);

        foreach (['Save20', ' save20 '] as $code) {
            RawSql::assertRejected(
                fn () => RawSql::insertRow('coupons', ['code' => $code, 'name' => 'x', 'discount_type' => 'PERCENTAGE', 'discount_value' => 5,
                    'starts_at' => '2026-01-01 00:00:00', 'expires_at' => '2027-01-01 00:00:00']),
                RawSql::DUPLICATE_KEY, 'coupons_code_unique',
            );
        }
    });

    it('rejects a maximum discount on a fixed-amount coupon at the database', function () {
        RawSql::assertRejected(
            fn () => RawSql::insertRow('coupons', ['code' => 'FIXMAX', 'name' => 'x', 'discount_type' => 'FIXED_AMOUNT', 'discount_value' => 100,
                'maximum_discount_amount' => 50, 'starts_at' => '2026-01-01 00:00:00', 'expires_at' => '2027-01-01 00:00:00']),
            RawSql::CHECK_VIOLATION, 'coupons_max_discount_percentage_only_check',
        );
    });

    it('stores only DRAFT, ACTIVE and DISABLED as a status, never EXPIRED', function () {
        RawSql::assertRejected(
            fn () => RawSql::insertRow('coupons', ['code' => 'EXP', 'name' => 'x', 'discount_type' => 'PERCENTAGE', 'discount_value' => 5, 'status' => 'EXPIRED',
                'starts_at' => '2026-01-01 00:00:00', 'expires_at' => '2027-01-01 00:00:00']),
            RawSql::CHECK_VIOLATION, 'coupons_status_check',
        );
    });

    it('refuses a direct delete of a used coupon (ON DELETE RESTRICT)', function () {
        $usage = CouponUsage::factory()->create();

        RawSql::assertRejected(fn () => DB::table('coupons')->where('id', $usage->coupon_id)->delete(), RawSql::FK_ROW_REFERENCED, 'coupon_usages');
    });

    it('counts per-customer usage from the usage rows, with no second counter', function () {
        $columns = collect(DB::select('SHOW COLUMNS FROM coupons'))->pluck('Field')->all();

        expect($columns)->toContain('usage_count')->not->toContain('per_customer_usage_count');
    });
});
