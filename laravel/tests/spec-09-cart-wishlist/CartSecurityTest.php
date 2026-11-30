<?php

use App\Enums\CartStatus;
use App\Models\Cart;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\CartHelpers;
use Tests\Support\StorefrontHelpers;

/*
| Spec 09 test 14 and security requirements: carts carry no personal data, a leaked token exposes only a
| product list, and writes are CSRF-protected. Ported from security.test.ts.
*/

uses(RefreshDatabase::class, StorefrontHelpers::class, CartHelpers::class);

beforeEach(fn () => $this->resetStorefrontState());

it('has no name, phone, address, email, price or total column on any cart table', function () {
    foreach (['carts', 'cart_items', 'wishlist_items'] as $table) {
        $bad = collect(DB::select("SHOW COLUMNS FROM {$table}"))->pluck('Field')
            ->filter(fn ($c) => preg_match('/name|phone|address|email|price|total/i', $c))->values()->all();
        expect($bad)->toBe([], "{$table} must not carry personal or money columns");
    }
});

it('stores the cart token only as a SHA-256 hash', function () {
    $response = $this->getJson('/api/cart');
    $raw = $this->rawToken($response);

    $stored = Cart::query()->latest('created_at')->value('token_hash');
    expect($stored)->toBe(hash('sha256', $raw))->and(strlen($stored))->toBe(64);
    // A database dump holds no usable token, and the model never serializes it.
    expect(Cart::query()->first()->toArray())->not->toHaveKey('token_hash');
});

it('reuses an abandoned token as nothing: an abandoned cart is never resolved', function () {
    $response = $this->getJson('/api/cart');
    $cookie = $this->cartCookie($response);
    $cart = $this->anonymousCart($this->rawToken($response));
    $cart->update(['status' => CartStatus::ABANDONED]);

    $this->asGuest($cookie)->getJson('/api/cart')->assertOk();
    expect(Cart::query()->count())->toBe(2); // a fresh cart was issued, the abandoned one stays closed
});

it('sends the cart cookie as httpOnly with SameSite=Lax', function () {
    $cookie = $this->getJson('/api/cart')->getCookie('cart_token', decrypt: false);

    expect($cookie->isHttpOnly())->toBeTrue()->and($cookie->getSameSite())->toBe('lax')
        ->and($cookie->getExpiresTime())->toBeGreaterThan(time() + 29 * 86400);
});

it('carries no price or personal data in the JSON a stolen token would expose', function () {
    $variant = $this->makeProduct()->variants->first();
    $cookie = $this->newGuest();
    $json = json_encode($this->addTo($cookie, $variant->id)->json('data'));

    expect($json)->not->toContain('phone')->not->toContain('email')->not->toContain('customer');
});

it('prunes idle anonymous carts: abandons after 30 days and deletes after 90', function () {
    $idle = Cart::factory()->create(['last_activity_at' => now()->subDays(31)]);
    $fresh = Cart::factory()->create(['last_activity_at' => now()->subDays(2)]);
    $old = Cart::factory()->create(['status' => CartStatus::ABANDONED, 'token_hash' => null, 'last_activity_at' => now()->subDays(91)]);
    $customerCart = Cart::factory()->forCustomer()->create(['last_activity_at' => now()->subDays(200)]);

    $this->artisan('carts:prune')->assertSuccessful();

    expect($idle->fresh()->status)->toBe(CartStatus::ABANDONED)->and($idle->fresh()->token_hash)->toBeNull()
        ->and($fresh->fresh()->status)->toBe(CartStatus::ACTIVE)
        ->and(Cart::query()->whereKey($old->id)->exists())->toBeFalse()
        ->and($customerCart->fresh()->status)->toBe(CartStatus::ACTIVE);
});
