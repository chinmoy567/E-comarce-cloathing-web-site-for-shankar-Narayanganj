<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\ErrorResponder;
use App\Http\Controllers\Controller;
use App\Http\Requests\Storefront\AddCartItemRequest;
use App\Http\Requests\Storefront\UpdateCartItemRequest;
use App\Services\Cart\CartPricingService;
use App\Services\Cart\CartService;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Cart JSON (/api/cart...) and the same actions as plain form posts (/cart/...) for visitors without
 * JavaScript. The acting cart always comes from the session or the cart_token cookie, never from a
 * request parameter. Every JSON response is no-store: a cart is per visitor and must never enter a shared cache.
 */
final class CartController extends Controller
{
    public function __construct(
        private readonly CartService $carts,
        private readonly CartPricingService $pricing,
    ) {}

    public function show(Request $request): JsonResponse|RedirectResponse
    {
        return $this->respond($request, null);
    }

    public function add(AddCartItemRequest $request): JsonResponse|RedirectResponse
    {
        $this->carts->addItem($this->carts->resolve($request), $request->validated('variant_id'), (int) $request->validated('quantity'));

        return $this->respond($request, 'Added to your cart.');
    }

    public function update(UpdateCartItemRequest $request, string $variantId): JsonResponse|RedirectResponse
    {
        $this->carts->setQuantity($this->carts->resolve($request), $variantId, (int) $request->validated('quantity'));

        return $this->respond($request, 'Your cart was updated.');
    }

    public function remove(Request $request, string $variantId): JsonResponse|RedirectResponse
    {
        $this->carts->removeItem($this->carts->resolve($request), $variantId);

        return $this->respond($request, 'The item was removed.');
    }

    public function clear(Request $request): JsonResponse|RedirectResponse
    {
        $this->carts->clear($this->carts->resolve($request));

        return $this->respond($request, 'Your cart is empty.');
    }

    /** JSON for /api callers, a redirect to the cart page for a plain form post. */
    private function respond(Request $request, ?string $status): JsonResponse|RedirectResponse
    {
        if (! ErrorResponder::isApi($request)) {
            return redirect()->route('cart')->with('status', $status);
        }

        $cart = $this->carts->resolve($request);

        return ApiResponse::ok($this->pricing->view($cart->id) + ['version' => $this->carts->version($cart->id)], 200, ['Cache-Control' => 'no-store, private']);
    }
}
