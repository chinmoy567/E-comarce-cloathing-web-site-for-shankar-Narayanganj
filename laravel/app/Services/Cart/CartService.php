<?php

namespace App\Services\Cart;

use App\Enums\CartStatus;
use App\Exceptions\NotFound;
use App\Models\Cart;
use App\Models\CartItem;
use App\Models\ProductVariant;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;

/**
 * Server-side carts (spec 09). A cart is owned by a signed-in customer or by an anonymous, hashed
 * cookie token; no endpoint ever takes a cart id. A cart holds no price, no personal data and no stock.
 */
final class CartService
{
    public const COOKIE = 'cart_token';

    /** Also a database CHECK on cart_items.quantity. */
    public const MAX_QUANTITY = 99;

    /** A lost deadlock victim is retried: writes to one cart are short and safe to repeat. */
    private const DEADLOCK_RETRIES = 3;

    // ---- who is the acting cart ------------------------------------------------------------

    /**
     * 1. a signed-in customer -> their ACTIVE cart; 2. a valid cart_token -> that anonymous cart;
     * 3. otherwise a fresh anonymous cart with a new token. With $create = false nothing is written
     * and null is returned when there is no cart yet (pages and the header badge use that).
     */
    public function resolve(Request $request, bool $create = true): ?Cart
    {
        // One cart per request: a second call (for example to build the response) must not create another.
        $cart = $request->attributes->get('cart');
        if ($cart instanceof Cart) {
            return $cart;
        }

        $cart = $this->find($request, $create);
        if ($cart !== null) {
            $request->attributes->set('cart', $cart);
        }

        return $cart;
    }

    private function find(Request $request, bool $create): ?Cart
    {
        $customerId = $request->user('customer')?->customer_id;
        if ($customerId !== null) {
            return $this->activeCartFor($customerId, $create);
        }

        $cart = $this->anonymousCart($request);
        if ($cart !== null || ! $create) {
            return $cart;
        }

        $raw = bin2hex(random_bytes(32)); // 256 bits; only its hash is stored
        $cart = $this->insertCart(null, $this->hash($raw));
        Cookie::queue(Cookie::make(
            self::COOKIE, $raw, (int) config('frabrilike.cart.cookie_days') * 1440, '/', null,
            $request->isSecure(), true, false, 'lax',
        ));

        return $cart;
    }

    /**
     * Header badge state: units in the acting cart and its version (last activity, unix seconds).
     * The version is the same for the same cart state on every render, so the browser can tell a
     * cached page from a newer cart. Never creates a cart.
     *
     * @return array{count: int, version: int}
     */
    public function badge(Request $request): array
    {
        $cart = $this->resolve($request, create: false);
        if ($cart === null) {
            return ['count' => 0, 'version' => 0];
        }

        return [
            'count' => (int) CartItem::query()->where('cart_id', $cart->id)->sum('quantity'),
            'version' => $this->version($cart->id),
        ];
    }

    /** Last activity of a cart as unix seconds, read fresh (every cart write stamps it first). */
    public function version(string $cartId): int
    {
        $at = Cart::query()->whereKey($cartId)->value('last_activity_at');

        return $at === null ? 0 : $at->getTimestamp();
    }

    // ---- lines -----------------------------------------------------------------------------

    /** Adds quantity to a line (creating it). Out-of-stock variants are allowed: nothing is reserved. */
    public function addItem(Cart $cart, string $variantId, int $quantity): void
    {
        $this->assertPurchasable($variantId);

        DB::transaction(function () use ($cart, $variantId, $quantity) {
            $this->touch($cart); // first: takes the cart row lock (see touch())
            $this->upsertLine($cart->id, $variantId, $quantity);
        }, self::DEADLOCK_RETRIES);
    }

    /** Replaces a line's quantity. */
    public function setQuantity(Cart $cart, string $variantId, int $quantity): void
    {
        DB::transaction(function () use ($cart, $variantId, $quantity) {
            $this->touch($cart);
            $item = CartItem::query()->where('cart_id', $cart->id)->where('product_variant_id', $variantId)
                ->lockForUpdate()->first() ?? throw new NotFound('That item is not in your cart.');
            $item->update(['quantity' => min($quantity, self::MAX_QUANTITY)]);
        }, self::DEADLOCK_RETRIES);
    }

    public function removeItem(Cart $cart, string $variantId): void
    {
        DB::transaction(function () use ($cart, $variantId) {
            $this->touch($cart);
            $deleted = CartItem::query()->where('cart_id', $cart->id)->where('product_variant_id', $variantId)->delete();
            if ($deleted === 0) {
                throw new NotFound('That item is not in your cart.');
            }
        }, self::DEADLOCK_RETRIES);
    }

    public function clear(Cart $cart): void
    {
        DB::transaction(function () use ($cart) {
            $this->touch($cart);
            CartItem::query()->where('cart_id', $cart->id)->delete();
        }, self::DEADLOCK_RETRIES);
    }

    // ---- merge on sign-in ------------------------------------------------------------------

    /**
     * Folds the visitor's anonymous cart into the customer's cart (quantities summed, capped at 99),
     * marks it ABANDONED and clears the token. All-or-nothing: a failure leaves the anonymous cart
     * untouched and merge-able at the next sign-in. Returns true when a cart was merged.
     */
    public function mergeAnonymousCart(Request $request, User $user): bool
    {
        $raw = $this->rawToken($request);
        if ($raw === null || $user->customer_id === null) {
            return false;
        }

        $merged = DB::transaction(function () use ($raw, $user) {
            $anonymous = Cart::query()->where('token_hash', $this->hash($raw))->where('status', CartStatus::ACTIVE->value)
                ->whereNull('customer_id')->lockForUpdate()->first();
            if ($anonymous === null) {
                return false;
            }

            $target = $this->activeCartFor($user->customer_id, true);
            $this->touch($target);
            foreach (CartItem::query()->where('cart_id', $anonymous->id)->get(['product_variant_id', 'quantity']) as $line) {
                $this->upsertLine($target->id, $line->product_variant_id, (int) $line->quantity);
            }

            $anonymous->forceFill(['status' => CartStatus::ABANDONED, 'token_hash' => null])->save();

            return true;
        }, self::DEADLOCK_RETRIES);

        // The token is useless either way once the visitor is signed in.
        Cookie::queue(Cookie::forget(self::COOKIE));

        return $merged;
    }

    // ---- housekeeping ----------------------------------------------------------------------

    /** @return array{abandoned: int, deleted: int} */
    public function prune(): array
    {
        $abandoned = Cart::query()->whereNull('customer_id')->where('status', CartStatus::ACTIVE->value)
            ->where('last_activity_at', '<', now()->subDays((int) config('frabrilike.cart.abandon_after_days')))
            ->update(['status' => CartStatus::ABANDONED->value, 'token_hash' => null]);

        $deleted = Cart::query()->whereNull('customer_id')->where('status', CartStatus::ABANDONED->value)
            ->where('last_activity_at', '<', now()->subDays((int) config('frabrilike.cart.delete_after_days')))
            ->delete();

        return ['abandoned' => $abandoned, 'deleted' => $deleted];
    }

    // ---- internals -------------------------------------------------------------------------

    private function activeCartFor(string $customerId, bool $create): ?Cart
    {
        $find = fn () => Cart::query()->where('customer_id', $customerId)->where('status', CartStatus::ACTIVE->value)->first();

        $cart = $find();
        if ($cart !== null || ! $create) {
            return $cart;
        }

        try {
            return $this->insertCart($customerId, null);
        } catch (QueryException $e) {
            // Two requests created the customer's cart at once: UNIQUE (active_customer_id) let one win.
            if (! $this->isDuplicateKey($e)) {
                throw $e;
            }

            return $find() ?? throw $e;
        }
    }

    private function anonymousCart(Request $request): ?Cart
    {
        $raw = $this->rawToken($request);

        return $raw === null ? null : Cart::query()->where('token_hash', $this->hash($raw))
            ->where('status', CartStatus::ACTIVE->value)->whereNull('customer_id')->first();
    }

    /** The one insert path, so the "always has an owner" rule (no CHECK in MySQL) holds everywhere. */
    private function insertCart(?string $customerId, ?string $tokenHash): Cart
    {
        if ($customerId === null && $tokenHash === null) {
            throw new LogicException('A cart must have an owner: a customer or an anonymous token.');
        }

        return Cart::query()->create(['customer_id' => $customerId, 'token_hash' => $tokenHash, 'status' => CartStatus::ACTIVE]);
    }

    /** One atomic upsert on UNIQUE (cart_id, product_variant_id): a double click makes one line, not two. */
    private function upsertLine(string $cartId, string $variantId, int $quantity): void
    {
        $quantity = max(1, min($quantity, self::MAX_QUANTITY));
        DB::statement(
            'INSERT INTO cart_items (id, cart_id, product_variant_id, quantity, added_at, updated_at)
             VALUES (?, ?, ?, ?, NOW(6), NOW(6))
             ON DUPLICATE KEY UPDATE quantity = LEAST(quantity + ?, ?), updated_at = NOW(6)',
            [(string) Str::uuid(), $cartId, $variantId, $quantity, $quantity, self::MAX_QUANTITY],
        );
    }

    /** A hidden, inactive or unknown variant is the same 404, so the cart cannot probe the catalogue. */
    private function assertPurchasable(string $variantId): void
    {
        $visible = ProductVariant::query()->whereKey($variantId)->where('is_active', true)
            ->whereHas('product', fn ($q) => $q->visibleOnStorefront())->exists();

        if (! $visible) {
            throw new NotFound('This product is not available.');
        }
    }

    /**
     * Stamps activity AND takes the cart row's exclusive lock. Every write to a cart starts here, so two
     * requests on the same cart queue up instead of both holding the foreign key's shared lock on it and
     * then each waiting to upgrade (that is a deadlock). Always the first statement of a cart write.
     */
    private function touch(Cart $cart): void
    {
        Cart::query()->whereKey($cart->id)->update(['last_activity_at' => now()]);
    }

    private function rawToken(Request $request): ?string
    {
        $raw = $request->cookie(self::COOKIE);

        return is_string($raw) && preg_match('/^[a-f0-9]{64}$/', $raw) === 1 ? $raw : null;
    }

    private function hash(string $raw): string
    {
        return hash('sha256', $raw);
    }

    private function isDuplicateKey(QueryException $e): bool
    {
        return (int) ($e->errorInfo[1] ?? 0) === 1062;
    }
}
