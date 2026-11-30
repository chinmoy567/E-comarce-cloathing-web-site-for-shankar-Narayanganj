<?php

namespace Tests\Support;

use App\Models\Cart;
use App\Models\CartItem;
use Illuminate\Testing\TestResponse;

/** Cookie plumbing for the cart tests (the test client keeps no cookie jar between calls). Use with `uses(CartHelpers::class)`. */
trait CartHelpers
{
    /** A new anonymous visitor: the cart_token value their browser would send back. */
    protected function newGuest(): string
    {
        return $this->cartCookie($this->getJson('/api/cart'));
    }

    /** The token value to send back. withCookie() encrypts it for the request, as the browser's copy would be. */
    protected function cartCookie(TestResponse $response): string
    {
        $cookie = $response->getCookie('cart_token');
        expect($cookie)->not->toBeNull();

        return $cookie->getValue();
    }

    /** The raw (decrypted) token, to compare against what is stored. */
    protected function rawToken(TestResponse $response): string
    {
        return $response->getCookie('cart_token')->getValue();
    }

    protected function asGuest(string $cookie): static
    {
        // JSON calls only carry cookies after withCredentials().
        return $this->withCookie('cart_token', $cookie)->withCredentials();
    }

    protected function addTo(string $cookie, string $variantId, int|float|string $quantity = 1): TestResponse
    {
        return $this->asGuest($cookie)->postJson('/api/cart/items', ['variant_id' => $variantId, 'quantity' => $quantity]);
    }

    protected function cartOf(string $cookie): array
    {
        return $this->asGuest($cookie)->getJson('/api/cart')->json('data');
    }

    protected function anonymousCart(string $rawToken): ?Cart
    {
        return Cart::query()->where('token_hash', hash('sha256', $rawToken))->first();
    }

    protected function quantityIn(Cart $cart, string $variantId): int
    {
        return (int) CartItem::query()->where('cart_id', $cart->id)->where('product_variant_id', $variantId)->value('quantity');
    }
}
