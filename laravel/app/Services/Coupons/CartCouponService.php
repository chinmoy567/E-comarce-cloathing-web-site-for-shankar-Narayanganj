<?php

namespace App\Services\Coupons;

use App\Services\Cart\CartPricingService;
use App\Services\Cart\CartService;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;

/**
 * Coupon preview for the visitor's own cart (10-coupon §8.15a). The cart is the server-side cart, so the client
 * sends a code and nothing else. A preview writes nothing to the database: no usage row, no counter. The one
 * thing kept is the applied code as a string in the session, so the cart page can show it again after a quantity
 * change; the discount is recomputed by the engine on every render, never stored (§8.15b, §8.16).
 */
final class CartCouponService
{
    public const SESSION_KEY = 'cart_coupon_code';

    public function __construct(
        private readonly CartService $carts,
        private readonly CartPricingService $pricing,
        private readonly CouponValidator $validator,
    ) {}

    public function preview(Request $request, string $code): CouponValidationResult
    {
        $cart = $this->carts->resolve($request, create: false);
        $lines = $cart === null ? [] : $this->pricing->resolveCartForPricing($cart->id)->lines;
        $customerId = $request->user('customer')?->customer_id;

        return $this->validator->validate(new CouponValidationInput(
            $code,
            $lines,
            $customerId,
            $customerId !== null, // the customer guard is for registered customers only
            CarbonImmutable::now(),
        ));
    }

    /** Keep the code of a valid coupon for this visitor's cart. */
    public function apply(Request $request, string $code): CouponValidationResult
    {
        $result = $this->preview($request, $code);
        if ($result->valid) {
            $request->session()->put(self::SESSION_KEY, $result->code);
        }

        return $result;
    }

    public function remove(Request $request): void
    {
        $request->session()->forget(self::SESSION_KEY);
    }

    /**
     * The applied coupon, revalidated now. A coupon that stopped being valid (expired, limit reached, cart below
     * the minimum) is dropped, and its message is returned so the page can say why.
     *
     * @return array{result: ?CouponValidationResult, dropped: ?string}
     */
    public function current(Request $request): array
    {
        $code = $request->session()->get(self::SESSION_KEY);
        if (! is_string($code) || $code === '') {
            return ['result' => null, 'dropped' => null];
        }

        $result = $this->preview($request, $code);
        if (! $result->valid) {
            $this->remove($request);

            return ['result' => null, 'dropped' => $result->message];
        }

        return ['result' => $result, 'dropped' => null];
    }
}
