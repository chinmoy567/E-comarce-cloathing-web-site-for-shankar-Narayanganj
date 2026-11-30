<?php

use App\Enums\CartStatus;
use App\Models\Cart;
use App\Models\CartItem;
use App\Models\Customer;
use App\Models\User;
use App\Services\Cart\CartService;
use Database\Factories\UserFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Tests\Support\CartHelpers;
use Tests\Support\StorefrontHelpers;

/*
| Spec 09 test 10, 11 and acceptance 9, 10: a guest cart merges into the account cart on sign-in and
| registration (quantities summed, atomic), and a customer has exactly one active cart.
| Ported from backend/tests/spec-09-cart-wishlist/cart-merge.test.ts.
*/

uses(RefreshDatabase::class, StorefrontHelpers::class, CartHelpers::class);

beforeEach(fn () => $this->resetStorefrontState());

const MERGE_PASSWORD = 'Another-Pass-2026';

function signInWithGuestCart(string $cookie, User $user)
{
    return test()->withCookie('cart_token', $cookie)
        ->post('/auth/login', ['phone_number' => $user->phone_number, 'password' => UserFactory::PASSWORD]);
}

it('merges a guest cart into the account cart on login, summing quantities (acceptance 9)', function () {
    $variant = $this->makeProduct([], 20)->variants->first();
    $user = User::factory()->customer()->create();
    $account = Cart::factory()->forCustomer(Customer::find($user->customer_id))->create();
    CartItem::factory()->create(['cart_id' => $account->id, 'product_variant_id' => $variant->id, 'quantity' => 2]);

    $guest = $this->getJson('/api/cart');
    $cookie = $this->cartCookie($guest);
    $this->addTo($cookie, $variant->id, 3);
    $anonymous = $this->anonymousCart($this->rawToken($guest));

    $response = signInWithGuestCart($cookie, $user)->assertRedirect('/account');

    expect($this->quantityIn($account, $variant->id))->toBe(5)
        ->and($account->fresh()->status)->toBe(CartStatus::ACTIVE)
        ->and($anonymous->fresh()->status)->toBe(CartStatus::ABANDONED)
        ->and($anonymous->fresh()->token_hash)->toBeNull();

    // The cart_token cookie is told to expire.
    $cleared = $response->getCookie('cart_token', decrypt: false);
    expect($cleared)->not->toBeNull()->and($cleared->getExpiresTime())->toBeLessThan(time());
});

it('moves a guest cart into a brand-new account cart on registration', function () {
    $variant = $this->makeProduct([], 20)->variants->first();
    $guest = $this->getJson('/api/cart');
    $cookie = $this->cartCookie($guest);
    $this->addTo($cookie, $variant->id, 2);

    $this->withCookie('cart_token', $cookie)->post('/auth/register', [
        'phone_number' => '01712345678', 'password' => MERGE_PASSWORD, 'password_confirmation' => MERGE_PASSWORD,
    ])->assertRedirect('/account');

    $customerId = User::query()->where('phone_number', '01712345678')->value('customer_id');
    $cart = Cart::query()->where('customer_id', $customerId)->where('status', 'ACTIVE')->sole();
    expect($this->quantityIn($cart, $variant->id))->toBe(2)
        ->and($this->anonymousCart($this->rawToken($guest)))->toBeNull(); // token hash cleared
});

it('shows the same cart in two browsers for a signed-in customer (acceptance 10)', function () {
    $variant = $this->makeProduct()->variants->first();
    $user = User::factory()->customer()->create();

    $this->actingAs($user, 'customer')->postJson('/api/cart/items', ['variant_id' => $variant->id, 'quantity' => 3])->assertOk();

    $this->actingAs($user, 'customer')->getJson('/api/cart')->assertOk()->assertJsonPath('data.itemCount', 3);
    expect(Cart::query()->where('customer_id', $user->customer_id)->count())->toBe(1);
});

it('leaves a guest cart that is not merged alone: no cookie, nothing to merge', function () {
    $user = User::factory()->customer()->create();

    $this->post('/auth/login', ['phone_number' => $user->phone_number, 'password' => UserFactory::PASSWORD])->assertRedirect('/account');
    expect(Cart::query()->count())->toBe(0);
});

it('is atomic: a failure mid-merge leaves the guest cart intact and re-mergeable', function () {
    $variant = $this->makeProduct([], 20)->variants->first();
    $other = $this->makeProduct([], 20)->variants->first();
    $user = User::factory()->customer()->create();

    $guest = $this->getJson('/api/cart');
    $cookie = $this->cartCookie($guest);
    $this->addTo($cookie, $variant->id, 2);
    $this->addTo($cookie, $other->id, 1);
    $anonymous = $this->anonymousCart($this->rawToken($guest));

    $explode = true;
    DB::listen(function ($query) use (&$explode) {
        // After the lines were copied, just before the guest cart is marked ABANDONED.
        if ($explode && str_starts_with($query->sql, 'update `carts` set') && str_contains($query->sql, '`status`')) {
            throw new RuntimeException('forced failure mid-merge');
        }
    });

    // Sign-in itself still succeeds: a cart problem never blocks a login.
    signInWithGuestCart($cookie, $user)->assertRedirect('/account');

    expect($anonymous->fresh()->status)->toBe(CartStatus::ACTIVE)
        ->and($anonymous->fresh()->token_hash)->not->toBeNull()
        ->and(CartItem::query()->where('cart_id', $anonymous->id)->count())->toBe(2)
        ->and(CartItem::query()->whereIn('cart_id', Cart::query()->where('customer_id', $user->customer_id)->select('id'))->count())->toBe(0);

    // The same guest cart merges at the next sign-in.
    $explode = false;
    $request = Request::create('/', 'GET', [], ['cart_token' => $this->rawToken($guest)]);
    expect(app(CartService::class)->mergeAnonymousCart($request, $user))->toBeTrue();
    $account = Cart::query()->where('customer_id', $user->customer_id)->sole();
    expect($this->quantityIn($account, $variant->id))->toBe(2)->and($this->quantityIn($account, $other->id))->toBe(1);
});

it('caps merged quantities at 99', function () {
    $variant = $this->makeProduct([], 200)->variants->first();
    $user = User::factory()->customer()->create();
    $account = Cart::factory()->forCustomer(Customer::find($user->customer_id))->create();
    CartItem::factory()->create(['cart_id' => $account->id, 'product_variant_id' => $variant->id, 'quantity' => 80]);

    $guest = $this->getJson('/api/cart');
    $cookie = $this->cartCookie($guest);
    $this->addTo($cookie, $variant->id, 50);

    signInWithGuestCart($cookie, $user);
    expect($this->quantityIn($account, $variant->id))->toBe(99);
});

it('allows only one ACTIVE cart per customer (test 11, database level)', function () {
    $customer = Customer::factory()->registered()->create();
    Cart::factory()->forCustomer($customer)->create();

    expect(fn () => Cart::factory()->forCustomer($customer)->create())->toThrow(\Illuminate\Database\QueryException::class);

    // An abandoned cart does not count against the limit.
    Cart::query()->where('customer_id', $customer->id)->update(['status' => 'ABANDONED']);
    Cart::factory()->forCustomer($customer)->create();
    expect(Cart::query()->where('customer_id', $customer->id)->count())->toBe(2);
});

it('refuses to create a cart with no owner (the rule MySQL cannot CHECK)', function () {
    $service = new ReflectionMethod(CartService::class, 'insertCart');

    expect(fn () => $service->invoke(app(CartService::class), null, null))->toThrow(LogicException::class);
});

it('does not read a customer-owned cart from a cookie', function () {
    $user = User::factory()->customer()->create();
    $raw = bin2hex(random_bytes(32));
    Cart::query()->create(['customer_id' => $user->customer_id, 'token_hash' => hash('sha256', $raw), 'status' => CartStatus::ACTIVE]);

    $this->withCookie('cart_token', $raw)->withCredentials()->getJson('/api/cart')->assertOk()->assertJsonPath('data.itemCount', 0);
});
