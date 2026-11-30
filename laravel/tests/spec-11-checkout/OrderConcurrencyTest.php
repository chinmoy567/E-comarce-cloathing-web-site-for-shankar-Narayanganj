<?php

use App\Enums\CartStatus;
use App\Models\Cart;
use App\Models\CartItem;
use App\Models\Coupon;
use App\Models\CouponUsage;
use App\Models\Customer;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Services\Orders\CreateOrderCommand;
use App\Services\Orders\OrderCreationService;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

use function Tests\Support\race;

require_once __DIR__.'/../Support/race.php';

/*
| Spec 11 tests 4 and 10, acceptance 5 and 17: several real PHP processes, each with its own MySQL connection, place
| orders at the same moment. No RefreshDatabase (the workers cannot see its open transaction), so this file cleans up
| after itself. Registered customers are used so no geography rows need to be committed.
*/

/** A closure for race(): places one order for an existing customer and cart, returning the outcome as a string. */
function placer(string $customerId, string $cartId, string $key, ?string $coupon): Closure
{
    return function () use ($customerId, $cartId, $key, $coupon) {
        $outcome = app(OrderCreationService::class)->createOrder(new CreateOrderCommand(
            $key, App\Enums\PaymentMethod::COD, $coupon, null, $customerId, null, Cart::query()->findOrFail($cartId),
        ));

        return ($outcome->replayed ? 'replayed:' : 'created:').$outcome->order->id;
    };
}

beforeEach(function () {
    Artisan::call('migrate', ['--force' => true]);
    $this->product = Product::factory()->create(['base_price' => '1000.00']);
    $this->variant = ProductVariant::factory()->create(['product_id' => $this->product->id, 'stock_quantity' => 50]);
    $this->customers = collect();
    $this->carts = collect();
    $this->makeBuyer = function () {
        $customer = Customer::factory()->registered()->create();
        $cart = Cart::factory()->forCustomer($customer)->create();
        CartItem::factory()->create(['cart_id' => $cart->id, 'product_variant_id' => $this->variant->id, 'quantity' => 1]);
        $this->customers->push($customer);
        $this->carts->push($cart);

        return [$customer, $cart];
    };
    $this->coupon = null;
});

afterEach(function () {
    $orderIds = Order::query()->whereIn('customer_id', $this->customers->pluck('id'))->pluck('id');
    CouponUsage::query()->whereIn('order_id', $orderIds)->delete();
    DB::table('shipments')->whereIn('order_id', $orderIds)->delete();
    DB::table('order_items')->whereIn('order_id', $orderIds)->delete();
    DB::table('order_status_history')->whereIn('order_id', $orderIds)->delete();
    Order::query()->whereIn('id', $orderIds)->delete();
    $this->carts->each(fn ($c) => $c->delete());
    $this->coupon?->delete();
    $this->customers->each(fn ($c) => $c->delete());
    DB::table('product_variants')->where('id', $this->variant->id)->delete();
    $categoryId = $this->product->category_id;
    $this->product->delete();
    // The product factory makes its own category outside any rolled-back transaction; it must not leak into later tests.
    DB::table('categories')->where('id', $categoryId)->delete();
    DB::table('cache')->where('key', 'like', '%order-create%')->delete();
});

it('produces exactly one order from concurrent requests carrying one idempotency key (acceptance 5)', function () {
    [$customer, $cart] = ($this->makeBuyer)();
    $key = (string) Str::uuid();

    $results = collect(race([
        placer($customer->id, $cart->id, $key, null),
        placer($customer->id, $cart->id, $key, null),
        placer($customer->id, $cart->id, $key, null),
    ]));

    $created = $results->filter(fn ($r) => $r['ok'] && str_starts_with($r['value'], 'created:'));
    // The others either found the in-flight lock, or arrived after the commit and got the original back. Never a second order.
    $others = $results->reject(fn ($r) => $r['ok'] && str_starts_with($r['value'], 'created:'));

    expect($created)->toHaveCount(1)
        ->and(Order::query()->where('customer_id', $customer->id)->count())->toBe(1)
        ->and($others->every(fn ($r) => ($r['ok'] && str_starts_with($r['value'], 'replayed:')) || (! $r['ok'] && in_array($r['code'], ['REQUEST_IN_PROGRESS', 'CART_EMPTY'], true))))->toBeTrue()
        ->and($cart->fresh()->status)->toBe(CartStatus::CONVERTED);
})->group('serial');

it('places one order, not two, when two keys race for the same cart', function () {
    [$customer, $cart] = ($this->makeBuyer)();

    $results = collect(race([
        placer($customer->id, $cart->id, (string) Str::uuid(), null),
        placer($customer->id, $cart->id, (string) Str::uuid(), null),
    ]));

    expect($results->filter(fn ($r) => $r['ok'])->count())->toBe(1)
        ->and($results->filter(fn ($r) => ! $r['ok'])->pluck('code')->all())->toBe(['CART_EMPTY'])
        ->and(Order::query()->where('customer_id', $customer->id)->count())->toBe(1);
})->group('serial');

it('lets exactly one order take the last coupon redemption and leaves the rest with no order (acceptance 17, test 10)', function () {
    $this->coupon = Coupon::factory()->create(['code' => 'LAST'.strtoupper(bin2hex(random_bytes(3))), 'usage_limit' => 1]);
    $buyers = collect(range(1, 4))->map(fn () => ($this->makeBuyer)());
    $closures = $buyers->map(fn ($b) => placer($b[0]->id, $b[1]->id, (string) Str::uuid(), $this->coupon->code))->all();

    $results = collect(race($closures));

    expect($results->filter(fn ($r) => $r['ok']))->toHaveCount(1)
        ->and($results->filter(fn ($r) => ! $r['ok'])->pluck('code')->unique()->all())->toBe(['COUPON_INVALID'])
        ->and(Order::query()->whereIn('customer_id', $this->customers->pluck('id'))->count())->toBe(1)
        ->and(CouponUsage::query()->where('coupon_id', $this->coupon->id)->count())->toBe(1)
        ->and((int) DB::table('coupons')->where('id', $this->coupon->id)->value('usage_count'))->toBe(1)
        // The losers' carts are untouched, so those customers can still check out without the coupon.
        ->and(Cart::query()->whereIn('id', $this->carts->pluck('id'))->where('status', CartStatus::ACTIVE->value)->count())->toBe(3);
})->group('serial');
