<?php

namespace App\Services\Cart;

use App\Exceptions\NotFound;
use App\Models\Product;
use App\Models\User;
use App\Models\WishlistItem;
use App\Services\Catalogue\PublicProductService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The wishlist (spec 09): products, not variants; registered customers only. Add is idempotent
 * through UNIQUE (customer_id, product_id). A wishlisted product that is no longer visible simply
 * drops out of the list. The wire identifier is the product slug, because the customer-safe product
 * projection (spec 07) deliberately exposes no products.id.
 */
final class WishlistService
{
    public function __construct(private readonly PublicProductService $catalogue) {}

    public function add(User $user, string $slug): void
    {
        $product = Product::query()->visibleOnStorefront()->where('products.slug', $slug)->first(['products.id'])
            ?? throw new NotFound('This product is not available.');

        // INSERT IGNORE: a second add (or a double click) is a no-op, not an error.
        DB::table('wishlist_items')->insertOrIgnore([
            'id' => (string) Str::uuid(), 'customer_id' => $user->customer_id, 'product_id' => $product->id,
        ]);
        $this->forget($user);
    }

    /** Removing something that is not there is a no-op too. */
    public function remove(User $user, string $slug): void
    {
        WishlistItem::query()->where('customer_id', $user->customer_id)
            ->whereIn('product_id', Product::query()->where('slug', $slug)->select('id'))->delete();
        $this->forget($user);
    }

    /**
     * Visible wishlisted products, newest first, as customer-safe summaries.
     *
     * @return Collection<int, array<string, mixed>>
     */
    public function list(User $user): Collection
    {
        $ids = WishlistItem::query()->where('customer_id', $user->customer_id)
            ->orderByDesc('created_at')->orderByDesc('id')
            ->limit((int) config('frabrilike.cart.wishlist_page_limit'))->pluck('product_id')->all();

        return $this->catalogue->summariesFor($ids);
    }

    /** Is this product on the signed-in customer's wishlist? One query per request, none for guests. */
    public function has(?User $user, string $slug): bool
    {
        if ($user?->customer_id === null) {
            return false;
        }

        // Remembered on the request itself, so it cannot outlive one request (tests, queue workers).
        $request = request();
        $key = 'wishlist.slugs.'.$user->customer_id;
        if (! $request->attributes->has($key)) {
            $request->attributes->set($key, WishlistItem::query()
                ->join('products', 'products.id', '=', 'wishlist_items.product_id')
                ->where('wishlist_items.customer_id', $user->customer_id)
                ->pluck('products.slug')->mapWithKeys(fn ($s) => [$s => true])->all());
        }

        return isset($request->attributes->get($key)[$slug]);
    }

    private function forget(User $user): void
    {
        request()->attributes->remove('wishlist.slugs.'.$user->customer_id);
    }
}
