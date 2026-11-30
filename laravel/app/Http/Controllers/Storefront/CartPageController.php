<?php

namespace App\Http\Controllers\Storefront;

use App\Http\Controllers\Controller;
use App\Services\Cart\CartPricingService;
use App\Services\Cart\CartService;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/** GET /cart: the cart page. It renders only what CartPricingService computed; it never creates a cart. */
final class CartPageController extends Controller
{
    public function __construct(
        private readonly CartService $carts,
        private readonly CartPricingService $pricing,
    ) {}

    public function show(Request $request): Response
    {
        $cart = $this->carts->resolve($request, create: false);
        $view = $cart === null
            ? ['lines' => [], 'itemCount' => 0, 'merchandiseSubtotal' => '0.00', 'hasUnavailableLines' => false, 'currency' => 'BDT', 'version' => 0]
            : $this->pricing->view($cart->id) + ['version' => $this->carts->version($cart->id)];

        return response()->view('storefront.cart', ['cart' => $view])
            ->header('Cache-Control', 'no-store, private');
    }
}
