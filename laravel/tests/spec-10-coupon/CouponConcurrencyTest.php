<?php

use App\Models\Coupon;
use App\Models\CouponUsage;
use App\Models\Customer;
use App\Models\Order;
use App\Services\Coupons\CouponService;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

use function Tests\Support\race;

require_once __DIR__.'/../Support/race.php';

/*
| Spec 10 tests 12 and 13, the highest-value tests of the slice (10-coupon §8.25): several real PHP processes, each with its
| own MySQL connection and its own order transaction, redeem the same coupon at the same moment. No RefreshDatabase: the
| workers cannot see its open transaction, so this file cleans up after itself.
*/

/** A closure for race(): one order transaction that redeems the coupon. It captures only ids. */
function redeemer(string $couponId, string $orderId, string $customerId, ?int $perCustomerLimit): Closure
{
    return function () use ($couponId, $orderId, $customerId, $perCustomerLimit) {
        $result = DB::transaction(fn () => app(CouponService::class)->recordCouponUsage($couponId, $orderId, $customerId, '100.00', $perCustomerLimit));

        return $result->ok ? 'ok' : $result->reason;
    };
}

beforeEach(function () {
    Artisan::call('migrate', ['--force' => true]);
    $this->coupon = Coupon::factory()->create(['usage_limit' => 1, 'code' => 'RACE'.strtoupper(bin2hex(random_bytes(3)))]);
    $this->customers = collect(range(1, 5))->map(fn () => Customer::factory()->create());
    $this->orders = $this->customers->map(fn ($c) => Order::factory()->create(['customer_id' => $c->id]));
});

afterEach(function () {
    CouponUsage::query()->where('coupon_id', $this->coupon->id)->delete();
    $this->coupon->delete();
    $this->orders->each->delete();
    $this->customers->each->delete();
});

it('lets exactly one of several concurrent redemptions take the last use (test 12)', function () {
    $couponId = $this->coupon->id;
    $closures = $this->orders->map(fn ($order) => redeemer($couponId, $order->id, $order->customer_id, null))->all();

    $results = collect(race($closures))->pluck('value');

    expect($results->filter(fn ($r) => $r === 'ok'))->toHaveCount(1)
        ->and($results->filter(fn ($r) => $r === 'USAGE_LIMIT_REACHED'))->toHaveCount(4)
        ->and((int) DB::table('coupons')->where('id', $couponId)->value('usage_count'))->toBe(1)
        ->and(CouponUsage::query()->where('coupon_id', $couponId)->count())->toBe(1);
})->group('serial');

it('never lets the counter pass the limit when more redeemers than uses compete', function () {
    Coupon::query()->whereKey($this->coupon->id)->update(['usage_limit' => 3]);
    $couponId = $this->coupon->id;
    $closures = $this->orders->map(fn ($order) => redeemer($couponId, $order->id, $order->customer_id, null))->all();

    $results = collect(race($closures))->pluck('value');

    expect($results->filter(fn ($r) => $r === 'ok'))->toHaveCount(3)
        ->and((int) DB::table('coupons')->where('id', $couponId)->value('usage_count'))->toBe(3)
        ->and(CouponUsage::query()->where('coupon_id', $couponId)->count())->toBe(3);
})->group('serial');

it('lets one customer win a per-customer limit of one when two orders are placed at once (test 13)', function () {
    Coupon::query()->whereKey($this->coupon->id)->update(['usage_limit' => null]);
    $couponId = $this->coupon->id;
    $customerId = $this->customers[0]->id;
    $second = Order::factory()->create(['customer_id' => $customerId]);
    $this->orders->push($second);

    $closures = [redeemer($couponId, $this->orders[0]->id, $customerId, 1), redeemer($couponId, $second->id, $customerId, 1)];

    $results = collect(race($closures))->pluck('value');

    expect($results->filter(fn ($r) => $r === 'ok'))->toHaveCount(1)
        ->and($results->filter(fn ($r) => $r === 'PER_CUSTOMER_LIMIT_REACHED'))->toHaveCount(1)
        ->and(CouponUsage::query()->where('coupon_id', $couponId)->where('customer_id', $customerId)->count())->toBe(1)
        ->and((int) DB::table('coupons')->where('id', $couponId)->value('usage_count'))->toBe(1);
})->group('serial');
