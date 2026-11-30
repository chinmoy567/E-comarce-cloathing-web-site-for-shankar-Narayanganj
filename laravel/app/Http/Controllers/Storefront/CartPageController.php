<?php

namespace App\Http\Controllers\Storefront;

use App\Http\Controllers\Controller;
use App\Models\GeoDistrict;
use App\Services\Cart\CartPricingService;
use App\Services\Cart\CartService;
use App\Services\Coupons\CartCouponService;
use App\Support\Money;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * GET /cart: the cart page. It renders only what CartPricingService and the coupon engine computed; it never
 * creates a cart. An applied coupon is revalidated on every render, so a changed cart re-prices the discount.
 */
final class CartPageController extends Controller
{
    public function __construct(
        private readonly CartService $carts,
        private readonly CartPricingService $pricing,
        private readonly CartCouponService $coupons,
    ) {}

    public function show(Request $request): Response
    {
        $cart = $this->carts->resolve($request, create: false);
        $view = $cart === null
            ? ['lines' => [], 'itemCount' => 0, 'merchandiseSubtotal' => '0.00', 'hasUnavailableLines' => false, 'currency' => 'BDT', 'version' => 0]
            : $this->pricing->view($cart->id) + ['version' => $this->carts->version($cart->id)];

        // The delivery-estimate chooser: every district name once, in order (names are the ones the shipping zones match).
        $view['districts'] = GeoDistrict::query()->distinct()->orderBy('name')->pluck('name')->all();

        // A signed-in customer is priced on their saved address (spec 21), so the chooser is for guests only.
        $view['registered'] = $request->user('customer') !== null;

        $applied = $this->coupons->current($request);
        $result = $applied['result'];
        $view['coupon'] = $result === null ? null : [
            'code' => $result->code,
            'discountAmount' => $result->discountAmount,
            'discountedSubtotal' => Money::fromMinor(Money::toMinor($view['merchandiseSubtotal']) - Money::toMinor($result->discountAmount)),
            'message' => $result->message,
        ];
        // Either a coupon that just stopped being valid, or the rejection of a plain form post.
        $view['couponError'] = $applied['dropped'] ?? session('coupon_error');

        return response()->view('storefront.cart', ['cart' => $view])
            ->header('Cache-Control', 'no-store, private');
    }
}
