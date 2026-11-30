<?php

namespace App\Http\Controllers\Api;

use App\Enums\AreaUnitType;
use App\Exceptions\ValidationFailed;
use App\Http\Controllers\Controller;
use App\Http\Requests\Storefront\CheckoutValidateRequest;
use App\Http\Requests\Storefront\ShippingQuoteRequest;
use App\Models\Customer;
use App\Services\Cart\CartPricingService;
use App\Services\Cart\CartService;
use App\Services\Checkout\CheckoutPricing;
use App\Services\Coupons\CartCouponService;
use App\Services\Shipping\ShippingCalculator;
use App\Services\Shipping\ShippingInput;
use App\Support\ApiResponse;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;

/**
 * Public, advisory shipping endpoints (spec 21). Both are inside the global public-ceiling limiter. Nothing here
 * is trusted at order creation: createOrder() recomputes from the persisted address. Neither writes a row, and
 * neither tallies an unmatched district (an anonymous caller must not grow that table).
 */
final class ShippingController extends Controller
{
    private const NO_STORE = ['Cache-Control' => 'no-store, private'];

    public function __construct(
        private readonly ShippingCalculator $shipping,
        private readonly CheckoutPricing $pricing,
        private readonly CartService $carts,
        private readonly CartPricingService $cartPricing,
    ) {}

    /** GET /api/shipping/quote: the charge for a district on the visitor's cart, before any coupon. No zone code, no customer data. */
    public function quote(ShippingQuoteRequest $request): JsonResponse
    {
        $cart = $this->carts->resolve($request, create: false);
        $subtotal = $cart === null ? '0.00' : $this->cartPricing->resolveCartForPricing($cart->id)->merchandiseSubtotal;

        $quote = $this->shipping->computeShipping(new ShippingInput(
            $request->validated('district'),
            AreaUnitType::from($request->validated('areaUnitType')) === AreaUnitType::THANA,
            $subtotal,
            CarbonImmutable::now(),
        ));

        return ApiResponse::ok($quote->toPublic(), 200, self::NO_STORE);
    }

    /**
     * POST /api/checkout/validate: subtotal, discount, shipping and total, all computed here (CheckoutPricing).
     * A registered customer is priced on their saved profile address, which is what createOrder() will use.
     * When the body has no couponCode key, the code applied on the cart page is used.
     */
    public function validateCheckout(CheckoutValidateRequest $request): JsonResponse
    {
        $cart = $this->carts->resolve($request, create: false);
        $priced = $cart === null ? null : $this->cartPricing->resolveCartForPricing($cart->id);
        if ($priced === null || $priced->lines === []) {
            throw $this->invalid('cart', 'Your cart is empty.');
        }

        $user = $request->user('customer');
        $customer = $user?->customer_id ? Customer::query()->find($user->customer_id) : null;
        if ($customer !== null) {
            if (trim((string) $customer->district) === '' || $customer->area_unit_type === null) {
                throw $this->invalid('district', 'Add your district to your profile to see the delivery charge.');
            }
            $district = $customer->district;
            $areaType = $customer->area_unit_type;
        } else {
            $delivery = $request->validated('delivery');
            if ($delivery === null) {
                throw $this->invalid('delivery', 'Choose your district to see the delivery charge.');
            }
            $district = $delivery['district'];
            $areaType = AreaUnitType::from($delivery['areaUnitType']);
        }

        $code = $request->has('couponCode') ? $request->validated('couponCode') : $request->session()->get(CartCouponService::SESSION_KEY);

        $result = $this->pricing->priceCheckout($priced, $code, $district, $areaType, $customer?->id, $customer !== null, CarbonImmutable::now());

        return ApiResponse::ok($result->toResponse(), 200, self::NO_STORE);
    }

    private function invalid(string $field, string $message): ValidationFailed
    {
        return ValidationFailed::withCode('VALIDATION_ERROR', $message, [['field' => $field, 'message' => $message]]);
    }
}
