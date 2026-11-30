<?php

use App\Models\Cart;
use App\Models\Category;
use App\Models\Customer;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\User;
use App\Services\Cart\CartService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

use function Tests\Support\race;

require_once __DIR__.'/../Support/race.php';

/*
| Spec 09 tests 5 and 11 under real concurrency (separate PHP processes, separate MySQL connections):
| a double-clicked Add to Cart makes one line, and two requests creating the same customer's first cart
| make one cart. No RefreshDatabase: the workers cannot see its open transaction, so this file cleans up.
*/

beforeEach(function () {
    Artisan::call('migrate', ['--force' => true]);
    $this->product = Product::factory()->create();
    $this->variant = ProductVariant::factory()->create(['product_id' => $this->product->id, 'stock_quantity' => 50]);
    $this->customer = Customer::factory()->registered()->create();
    $this->user = User::factory()->create([
        'role' => 'CUSTOMER', 'user_identifier' => null, 'phone_number' => $this->customer->phone_number, 'customer_id' => $this->customer->id,
    ]);
});

afterEach(function () {
    Cart::query()->where('customer_id', $this->customer->id)->delete();
    Cart::query()->whereNull('customer_id')->whereIn('id', DB::table('cart_items')->where('product_variant_id', $this->variant->id)->pluck('cart_id'))->delete();
    $categoryId = $this->product->category_id;
    Product::query()->whereKey($this->product->id)->get()->each->delete();
    Category::query()->whereKey($categoryId)->delete();
    User::query()->whereKey($this->user->id)->delete();
    Customer::query()->whereKey($this->customer->id)->delete();
});

it('makes one line with a summed quantity when the same variant is added at the same moment (test 5)', function () {
    $cart = Cart::factory()->create();
    [$cartId, $variantId] = [$cart->id, $this->variant->id];

    $closures = [];
    foreach (range(1, 6) as $n) {
        $closures[] = function () use ($cartId, $variantId) {
            app(CartService::class)->addItem(Cart::query()->findOrFail($cartId), $variantId, 1);

            return 'added';
        };
    }
    $results = collect(race($closures));

    expect($results->where('ok', true))->toHaveCount(6)
        ->and(DB::table('cart_items')->where('cart_id', $cartId)->count())->toBe(1)
        ->and((int) DB::table('cart_items')->where('cart_id', $cartId)->value('quantity'))->toBe(6);
})->group('serial');

it('creates exactly one active cart when one customer first loads their cart in several requests at once (test 11)', function () {
    $userId = $this->user->id;

    $closures = [];
    foreach (range(1, 6) as $n) {
        $closures[] = function () use ($userId) {
            $request = Request::create('/api/cart');
            $request->setUserResolver(fn () => User::query()->find($userId));

            return app(CartService::class)->resolve($request)->id;
        };
    }
    $results = collect(race($closures));

    expect($results->where('ok', true))->toHaveCount(6)
        ->and($results->pluck('value')->unique())->toHaveCount(1)
        ->and(Cart::query()->where('customer_id', $this->customer->id)->where('status', 'ACTIVE')->count())->toBe(1);
})->group('serial');
