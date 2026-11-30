<?php

use App\Enums\ProductStatus;
use App\Models\Category;
use App\Models\ProductVariant;
use App\Services\Cart\CartPricingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Tests\Support\CartHelpers;
use Tests\Support\StorefrontHelpers;

/*
| Spec 09 tests 1-9, 11-12 and acceptance 1-8, 11-13, 16: cart CRUD, server-side pricing, visibility,
| anonymous isolation. Ported from backend/tests/spec-09-cart-wishlist/cart-operations.test.ts.
*/

uses(RefreshDatabase::class, StorefrontHelpers::class, CartHelpers::class);

beforeEach(fn () => $this->resetStorefrontState());

describe('identity and cookie (acceptance 1, 12, 16)', function () {
    it('issues an httpOnly cart_token, stores only its hash and answers no-store', function () {
        $response = $this->getJson('/api/cart')->assertOk()
            ->assertJsonPath('data.itemCount', 0)->assertJsonPath('data.merchandiseSubtotal', '0.00')
            ->assertJsonPath('data.currency', 'BDT');

        expect($response->headers->get('Cache-Control'))->toContain('no-store');
        $cookie = $response->getCookie('cart_token', decrypt: false);
        expect($cookie->isHttpOnly())->toBeTrue()->and($cookie->getSameSite())->toBe('lax');

        $raw = $this->rawToken($response);
        expect($raw)->toMatch('/^[a-f0-9]{64}$/')
            ->and(DB::table('carts')->where('token_hash', $raw)->exists())->toBeFalse()
            ->and(DB::table('carts')->where('token_hash', hash('sha256', $raw))->exists())->toBeTrue();
    });

    it('gives two visitors separate carts and a forged token an empty fresh cart', function () {
        $variant = $this->makeProduct()->variants->first();
        $a = $this->newGuest();
        $b = $this->newGuest();
        $this->addTo($a, $variant->id)->assertOk();

        expect($this->cartOf($b)['itemCount'])->toBe(0);

        $forged = $this->withUnencryptedCookie('cart_token', 'deadbeef')->withCredentials()->getJson('/api/cart')->assertOk();
        expect($forged->json('data.itemCount'))->toBe(0)
            ->and($forged->getCookie('cart_token', decrypt: false))->not->toBeNull();

        // A well-formed token that matches no cart also just gets a fresh one.
        $unknown = $this->withUnencryptedCookie('cart_token', str_repeat('a', 64))->withCredentials()->getJson('/api/cart')->assertOk();
        expect($unknown->json('data.itemCount'))->toBe(0);
    });

    it('exposes no route that takes a cart id (acceptance 11)', function () {
        foreach (Route::getRoutes() as $route) {
            if (str_contains($route->uri(), 'cart')) {
                expect($route->parameterNames())->not->toContain('cartId')->not->toContain('cart_id')->not->toContain('cart');
            }
        }
        $this->getJson('/api/cart/00000000-0000-4000-8000-000000000000')->assertNotFound();
    });
});

describe('prices come from the catalogue (tests 1-4)', function () {
    it('rejects client-supplied price and total fields instead of ignoring them', function () {
        $variant = $this->makeProduct()->variants->first();
        foreach (['unit_price', 'unitPrice', 'lineTotal', 'subtotal', 'price', 'total'] as $field) {
            $this->postJson('/api/cart/items', ['variant_id' => $variant->id, 'quantity' => 1, $field => 1])
                ->assertStatus(400)->assertJsonPath('error.code', 'VALIDATION_ERROR')
                ->assertJsonPath('error.details.0.field', $field);
        }
        expect(DB::table('cart_items')->count())->toBe(0);
    });

    it('prices a line from the catalogue with decimal-safe totals, and a price change shows with no cart write', function () {
        $variant = $this->makeProduct(['base_price' => '50.00'], 10, null, ['price' => '33.33'])->variants->first();
        $cookie = $this->newGuest();

        $line = $this->addTo($cookie, $variant->id, 3)->assertOk()->json('data');
        expect($line['lines'][0])->toMatchArray(['unitPrice' => '33.33', 'quantity' => 3, 'lineTotal' => '99.99'])
            ->and($line['merchandiseSubtotal'])->toBe('99.99');

        $writes = DB::table('cart_items')->value('updated_at');
        ProductVariant::query()->whereKey($variant->id)->update(['price' => '40.00']);

        expect($this->cartOf($cookie)['merchandiseSubtotal'])->toBe('120.00')
            ->and(DB::table('cart_items')->value('updated_at'))->toBe($writes);
    });

    it('has no price or total column on any cart table', function () {
        foreach (['carts', 'cart_items'] as $table) {
            expect(collect(DB::select("SHOW COLUMNS FROM {$table}"))->pluck('Field')->filter(fn ($c) => preg_match('/price|total|amount/i', $c)))->toBeEmpty();
        }
    });

    it('uses the variant price when set and products.base_price otherwise (price precedence)', function () {
        $own = $this->makeProduct(['base_price' => '100.10'], 5, null, ['price' => '75.00', 'compare_at_price' => '999.00'])->variants->first();
        $fallback = $this->makeProduct(['base_price' => '100.10'], 5)->variants->first();
        $fallback->update(['price' => null]);
        $cookie = $this->newGuest();
        $this->addTo($cookie, $own->id);
        $this->addTo($cookie, $fallback->id);

        $lines = collect($this->cartOf($cookie)['lines'])->keyBy('variantId');
        expect($lines[$own->id]['unitPrice'])->toBe('75.00')->and($lines[$fallback->id]['unitPrice'])->toBe('100.10');
    });

    it('sums money exactly where floating point would drift', function () {
        $a = $this->makeProduct(['base_price' => '0.10'], 50, null, ['price' => '0.10'])->variants->first();
        $b = $this->makeProduct(['base_price' => '0.20'], 50, null, ['price' => '0.20'])->variants->first();
        $cookie = $this->newGuest();
        $this->addTo($cookie, $a->id, 3);

        expect($this->addTo($cookie, $b->id, 3)->json('data.merchandiseSubtotal'))->toBe('0.90');

        $c = $this->makeProduct(['base_price' => '19.99'], 99, null, ['price' => '19.99'])->variants->first();
        $this->addTo($cookie, $c->id, 99);
        expect($this->cartOf($cookie)['merchandiseSubtotal'])->toBe('1979.91'); // 0.30 + 0.60 + 19.99 x 99
    });
});

describe('lines (tests 5, 6, 8)', function () {
    it('keeps one line per variant, summing repeated adds and capping at 99', function () {
        $variant = $this->makeProduct()->variants->first();
        $cookie = $this->newGuest();
        $this->addTo($cookie, $variant->id);
        $this->addTo($cookie, $variant->id);

        $cart = $this->cartOf($cookie);
        expect($cart['lines'])->toHaveCount(1)->and($cart['lines'][0]['quantity'])->toBe(2)->and($cart['itemCount'])->toBe(2);

        $this->addTo($cookie, $variant->id, 60);
        $this->addTo($cookie, $variant->id, 60);
        expect($this->cartOf($cookie)['lines'][0]['quantity'])->toBe(99);
    });

    it('rejects quantities outside 1-99 in the API', function () {
        $variant = $this->makeProduct()->variants->first();
        $cookie = $this->newGuest();
        foreach ([0, 100, -1, 1.5, 'x'] as $quantity) {
            $this->addTo($cookie, $variant->id, $quantity)->assertStatus(400)->assertJsonPath('error.code', 'VALIDATION_ERROR');
        }
        $this->addTo($cookie, $variant->id)->assertOk();
        $this->asGuest($cookie)->patchJson("/api/cart/items/{$variant->id}", ['quantity' => 0])->assertStatus(400);
        $this->asGuest($cookie)->patchJson("/api/cart/items/{$variant->id}", ['quantity' => 100])->assertStatus(400);
        $this->postJson('/api/cart/items', ['variant_id' => 'not-a-uuid', 'quantity' => 1])->assertStatus(400);
    });

    it('rejects quantities outside 1-99 in the database too', function () {
        $variant = $this->makeProduct()->variants->first();
        $cart = $this->anonymousCart($this->rawToken($this->getJson('/api/cart')));

        foreach ([0, 100, -5] as $quantity) {
            expect(fn () => DB::table('cart_items')->insert([
                'id' => (string) str()->uuid(), 'cart_id' => $cart->id, 'product_variant_id' => $variant->id, 'quantity' => $quantity,
            ]))->toThrow(\Illuminate\Database\QueryException::class);
        }
    });

    it('replaces on PATCH, removes on DELETE, and answers 404 for a line that is not there', function () {
        $variant = $this->makeProduct()->variants->first();
        $cookie = $this->newGuest();
        $this->addTo($cookie, $variant->id, 2);

        $this->asGuest($cookie)->patchJson("/api/cart/items/{$variant->id}", ['quantity' => 5])->assertOk()->assertJsonPath('data.lines.0.quantity', 5);
        $this->asGuest($cookie)->deleteJson("/api/cart/items/{$variant->id}")->assertOk()->assertJsonPath('data.lines', []);
        $this->asGuest($cookie)->deleteJson("/api/cart/items/{$variant->id}")->assertNotFound()->assertJsonPath('error.code', 'NOT_FOUND');
        $this->asGuest($cookie)->patchJson("/api/cart/items/{$variant->id}", ['quantity' => 1])->assertNotFound();
    });

    it('empties the cart on DELETE /api/cart', function () {
        $variant = $this->makeProduct()->variants->first();
        $cookie = $this->newGuest();
        $this->addTo($cookie, $variant->id, 2);

        $this->asGuest($cookie)->deleteJson('/api/cart')->assertOk()->assertJsonPath('data.itemCount', 0);
    });

    it('allows an out-of-stock add, flags it and reserves nothing (§5.1)', function () {
        $variant = $this->makeProduct([], 1)->variants->first();
        $cookie = $this->newGuest();

        $response = $this->addTo($cookie, $variant->id, 5)->assertOk();
        expect($response->json('data.lines.0'))->toMatchArray(['availability' => 'OUT_OF_STOCK', 'availableQuantity' => 1])
            ->and($response->json('data.hasUnavailableLines'))->toBeTrue()
            ->and($variant->fresh()->stock_quantity)->toBe(1);

        $sold = $this->makeProduct([], 0)->variants->first();
        $zero = $this->addTo($cookie, $sold->id)->assertOk()->json('data.lines');
        expect(collect($zero)->firstWhere('variantId', $sold->id))->toMatchArray(['availability' => 'OUT_OF_STOCK', 'availableQuantity' => 0])
            ->and($sold->fresh()->stock_quantity)->toBe(0);
    });

    it('reports an in-stock line as AVAILABLE with no availableQuantity', function () {
        $variant = $this->makeProduct([], 10)->variants->first();
        $cookie = $this->newGuest();

        $line = $this->addTo($cookie, $variant->id, 2)->json('data.lines.0');
        expect($line['availability'])->toBe('AVAILABLE')->and($line['availableQuantity'])->toBeNull()
            ->and($this->cartOf($cookie)['hasUnavailableLines'])->toBeFalse();
    });

    it('builds the variant label and image for a line', function () {
        $product = $this->makeVariantProduct(['base_price' => '10.00'], [['M', 'Black', 3]]);
        $this->withImage($product);
        $cookie = $this->newGuest();

        $line = $this->addTo($cookie, $product->variants->first()->id)->json('data.lines.0');
        expect($line['variantLabel'])->toContain('M')->toContain('Black')->toContain(' / ')
            ->and($line['image']['url'])->not->toBeEmpty()->and($line['productSlug'])->toBe($product->slug);
    });
});

describe('hidden products are unreachable and indistinguishable (test 7)', function () {
    it('answers 404 with the same body for a missing variant and for an inactive variant, product or category', function () {
        $cookie = $this->newGuest();
        $missing = $this->addTo($cookie, '00000000-0000-4000-8000-000000000000')->assertNotFound();

        $cases = [
            'variant' => fn ($p) => $p->variants->first()->update(['is_active' => false]),
            'product' => fn ($p) => $p->update(['status' => ProductStatus::INACTIVE]),
            'category' => fn ($p) => $p->category->update(['status' => ProductStatus::INACTIVE]),
        ];
        foreach ($cases as $label => $hide) {
            $product = $this->makeProduct();
            $variantId = $product->variants->first()->id;
            $hide($product);

            $response = $this->addTo($cookie, $variantId);
            expect($response->status())->toBe(404, $label)
                ->and($response->json('error'))->toBe($missing->json('error'));
        }
    });

    it('also hides a variant whose parent category is inactive', function () {
        $parent = Category::factory()->create(['status' => ProductStatus::INACTIVE]);
        $child = Category::factory()->create(['parent_id' => $parent->id]);
        $variant = $this->makeProduct([], 5, $child)->variants->first();

        $this->addTo($this->newGuest(), $variant->id)->assertNotFound();
    });

    it('marks a line UNAVAILABLE when its product is hidden after it was added', function () {
        $product = $this->makeProduct();
        $variant = $product->variants->first();
        $cookie = $this->newGuest();
        $this->addTo($cookie, $variant->id);
        $product->update(['status' => ProductStatus::INACTIVE]);

        $cart = $this->cartOf($cookie);
        expect($cart['lines'][0]['availability'])->toBe('UNAVAILABLE')->and($cart['hasUnavailableLines'])->toBeTrue();
    });
});

describe('one function, one answer (test 12, acceptance 13)', function () {
    it('resolveCartForPricing agrees with GET /api/cart and returns the ids coupons and orders need', function () {
        $product = $this->makeProduct(['base_price' => '33.33'], 10, null, ['price' => '33.33']);
        $variant = $product->variants->first();
        $response = $this->getJson('/api/cart');
        $cookie = $this->cartCookie($response);
        $this->addTo($cookie, $variant->id, 3);

        $view = $this->cartOf($cookie);
        $priced = app(CartPricingService::class)->resolveCartForPricing($this->anonymousCart($this->rawToken($response))->id);

        expect($priced->merchandiseSubtotal)->toBe($view['merchandiseSubtotal'])->toBe('99.99')
            ->and($priced->lines[0])->toMatchArray([
                'variant_id' => $variant->id, 'product_id' => $product->id, 'category_id' => $product->category_id,
                'quantity' => 3, 'unit_price' => '33.33', 'line_total' => '99.99',
            ])->and($priced->unavailable)->toBe([]);
    });

    it('lists out-of-stock and unavailable lines in unavailable[]', function () {
        $low = $this->makeProduct([], 2)->variants->first();
        $hiddenProduct = $this->makeProduct();
        $response = $this->getJson('/api/cart');
        $cookie = $this->cartCookie($response);
        $this->addTo($cookie, $low->id, 5);
        $this->addTo($cookie, $hiddenProduct->variants->first()->id);
        $hiddenProduct->update(['status' => ProductStatus::INACTIVE]);

        $unavailable = collect(app(CartPricingService::class)->resolveCartForPricing($this->anonymousCart($this->rawToken($response))->id)->unavailable)->keyBy('variant_id');
        expect($unavailable[$low->id])->toMatchArray(['reason' => 'OUT_OF_STOCK', 'available' => 2])
            ->and($unavailable[$hiddenProduct->variants->first()->id])->toMatchArray(['reason' => 'UNAVAILABLE', 'available' => 0]);
    });
});

describe('the cart page (acceptance 17-18)', function () {
    it('renders the server subtotal verbatim and never creates a cart', function () {
        $this->get('/cart')->assertOk()->assertSee('Your cart is empty')
            ->assertHeader('Cache-Control');
        expect(DB::table('carts')->count())->toBe(0);

        $variant = $this->makeProduct(['name' => 'Cotton Tee', 'base_price' => '33.33'], 10, null, ['price' => '33.33'])->variants->first();
        $cookie = $this->newGuest();
        $this->addTo($cookie, $variant->id, 3);

        $page = $this->asGuest($cookie)->get('/cart')->assertOk()->assertSee('Cotton Tee')->assertSee('৳ 99.99');
        expect($page->headers->get('Cache-Control'))->toContain('no-store');
        $page->assertSee('Shipping')->assertSee('Continue Shopping');
    });

    it('flags unavailable lines on the page and disables Checkout', function () {
        $variant = $this->makeProduct([], 1)->variants->first();
        $cookie = $this->newGuest();
        $this->addTo($cookie, $variant->id, 4);

        $this->asGuest($cookie)->get('/cart')->assertOk()->assertSee('Only 1 left in stock')->assertSee('Fix them above to continue');
    });

    it('does not add up line totals in JavaScript (acceptance 18)', function () {
        $js = file_get_contents(resource_path('js/app.js'));
        foreach (['reduce(', 'lineTotal', 'merchandiseSubtotal', 'unitPrice'] as $needle) {
            expect($js)->not->toContain($needle);
        }
    });

    it('works as plain form posts without JavaScript', function () {
        $variant = $this->makeProduct()->variants->first();
        $cookie = $this->newGuest();

        $this->asGuest($cookie)->post('/cart/items', ['variant_id' => $variant->id, 'quantity' => 2])->assertRedirect('/cart');
        expect($this->cartOf($cookie)['itemCount'])->toBe(2);
        $this->asGuest($cookie)->patch("/cart/items/{$variant->id}", ['quantity' => 4])->assertRedirect('/cart');
        expect($this->cartOf($cookie)['itemCount'])->toBe(4);
        $this->asGuest($cookie)->delete("/cart/items/{$variant->id}")->assertRedirect('/cart');
        expect($this->cartOf($cookie)['itemCount'])->toBe(0);
    });

    it('shows the cart count in the header badge without creating a cart for a first-time visitor', function () {
        $this->get('/')->assertOk();
        expect(DB::table('carts')->count())->toBe(0);

        $variant = $this->makeProduct()->variants->first();
        $cookie = $this->newGuest();
        $this->addTo($cookie, $variant->id, 3);
        $this->asGuest($cookie)->get('/')->assertSee('data-count="3"', false);
    });
});
