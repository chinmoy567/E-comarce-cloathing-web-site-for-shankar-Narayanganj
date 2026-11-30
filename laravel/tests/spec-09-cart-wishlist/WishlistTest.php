<?php

use App\Enums\ProductStatus;
use App\Models\User;
use App\Models\WishlistItem;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\StorefrontHelpers;

/*
| Spec 09 test 13 and acceptance 14, 15: the wishlist is registered-customer only, idempotent, and a
| wishlisted product that stops being visible drops out. Ported from wishlist.test.ts.
*/

uses(RefreshDatabase::class, StorefrontHelpers::class);

beforeEach(fn () => $this->resetStorefrontState());

it('requires a signed-in customer: 401 for JSON, a redirect to sign in for a page', function () {
    $product = $this->makeProduct();

    $this->postJson('/account/wishlist', ['slug' => $product->slug])->assertStatus(401);
    $this->deleteJson("/account/wishlist/{$product->slug}")->assertStatus(401);
    $this->get('/account/wishlist')->assertRedirect('/auth/login');
    // A signed-out tap on a product card is sent to sign in, and nothing is saved.
    $this->from("/product/{$product->slug}")->post('/account/wishlist', ['slug' => $product->slug])->assertRedirect('/auth/login');
    expect(WishlistItem::query()->count())->toBe(0);
});

it('is idempotent: adding twice leaves one row', function () {
    $product = $this->makeProduct();
    $user = User::factory()->customer()->create();

    $this->actingAs($user, 'customer')->postJson('/account/wishlist', ['slug' => $product->slug])->assertOk()->assertJsonPath('data.saved', true);
    $this->actingAs($user, 'customer')->postJson('/account/wishlist', ['slug' => $product->slug])->assertOk();

    expect(WishlistItem::query()->where('customer_id', $user->customer_id)->count())->toBe(1);
});

it('lists wishlisted products, hides ones that become inactive, and removes on DELETE', function () {
    $keep = $this->makeProduct(['name' => 'Keep Me']);
    $drop = $this->makeProduct(['name' => 'Drop Me']);
    $user = User::factory()->customer()->create();
    foreach ([$keep, $drop] as $product) {
        WishlistItem::factory()->create(['customer_id' => $user->customer_id, 'product_id' => $product->id]);
    }

    $this->actingAs($user, 'customer')->get('/account/wishlist')->assertOk()->assertSee('Keep Me')->assertSee('Drop Me');

    $drop->update(['status' => ProductStatus::INACTIVE]);
    $this->actingAs($user, 'customer')->get('/account/wishlist')->assertOk()->assertSee('Keep Me')->assertDontSee('Drop Me');
    // The row is kept, so it reappears if the product is switched back on.
    expect(WishlistItem::query()->count())->toBe(2);

    $this->actingAs($user, 'customer')->deleteJson("/account/wishlist/{$keep->slug}")->assertOk()->assertJsonPath('data.saved', false);
    expect(WishlistItem::query()->where('product_id', $keep->id)->exists())->toBeFalse();
});

it('shows an empty state', function () {
    $this->actingAs(User::factory()->customer()->create(), 'customer')->get('/account/wishlist')->assertOk()->assertSee('Your wishlist is empty');
});

it('returns 404 for an unknown or hidden product and rejects extra fields', function () {
    $user = User::factory()->customer()->create();
    $hidden = $this->makeProduct(['status' => ProductStatus::INACTIVE]);

    $this->actingAs($user, 'customer')->postJson('/account/wishlist', ['slug' => 'no-such-product'])->assertNotFound();
    $this->actingAs($user, 'customer')->postJson('/account/wishlist', ['slug' => $hidden->slug])->assertNotFound();
    $this->actingAs($user, 'customer')->postJson('/account/wishlist', ['slug' => $this->makeProduct()->slug, 'customer_id' => 'x'])->assertStatus(400);
    expect(WishlistItem::query()->count())->toBe(0);
});

it('never shows or changes another customer wishlist', function () {
    $product = $this->makeProduct(['name' => 'Private Pick']);
    $owner = User::factory()->customer()->create();
    $other = User::factory()->customer()->create();
    WishlistItem::factory()->create(['customer_id' => $owner->customer_id, 'product_id' => $product->id]);

    $this->actingAs($other, 'customer')->get('/account/wishlist')->assertDontSee('Private Pick');
    $this->actingAs($other, 'customer')->deleteJson("/account/wishlist/{$product->slug}")->assertOk();
    expect(WishlistItem::query()->where('customer_id', $owner->customer_id)->count())->toBe(1);
});

it('shows Add / Remove on the product card depending on the saved state', function () {
    $product = $this->makeProduct(['name' => 'Heart Tee']);
    $user = User::factory()->customer()->create();

    $this->get('/products')->assertSee('Add to Wishlist');
    $this->actingAs($user, 'customer')->get('/products')->assertSee('Add to Wishlist')->assertDontSee('Remove from Wishlist');

    WishlistItem::factory()->create(['customer_id' => $user->customer_id, 'product_id' => $product->id]);
    $this->actingAs($user, 'customer')->get('/products')->assertSee('Remove from Wishlist');
});

it('offers the wishlist action on an out-of-stock product page', function () {
    $product = $this->makeProduct([], 0);

    $this->get("/product/{$product->slug}")->assertOk()->assertSee('Add to Wishlist')->assertDontSee('Add to Cart');
});

it('has one row per customer and product by constraint', function () {
    $product = $this->makeProduct();
    $user = User::factory()->customer()->create();
    WishlistItem::factory()->create(['customer_id' => $user->customer_id, 'product_id' => $product->id]);

    expect(fn () => WishlistItem::factory()->create(['customer_id' => $user->customer_id, 'product_id' => $product->id]))
        ->toThrow(\Illuminate\Database\QueryException::class);
});
