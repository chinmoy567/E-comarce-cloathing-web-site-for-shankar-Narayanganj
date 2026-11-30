<?php

namespace App\Http\Controllers\Api;

use App\Enums\PaymentMethod;
use App\Http\Controllers\Controller;
use App\Http\Requests\Storefront\CreateOrderRequest;
use App\Http\Requests\Storefront\PaymentSubmissionRequest;
use App\Services\Cart\CartService;
use App\Services\Coupons\CartCouponService;
use App\Services\Orders\CreateOrderCommand;
use App\Services\Orders\OrderCreationService;
use App\Services\Orders\OrderPresenter;
use App\Services\Orders\PaymentSubmissionService;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Checkout JSON endpoints (spec 11), called by the checkout page. All of them are public by design: a guest has
 * no session (06-rbac 5.19). Nothing here accepts a price, a total or a status.
 */
final class OrderController extends Controller
{
    private const NO_STORE = ['Cache-Control' => 'no-store, private'];

    public function __construct(
        private readonly OrderCreationService $orders,
        private readonly PaymentSubmissionService $payments,
        private readonly CartService $carts,
    ) {}

    /** GET /api/checkout/config: which payment methods are on, and the bKash merchant number (a public instruction). */
    public function config(): JsonResponse
    {
        $merchant = trim((string) config('frabrilike.checkout.bkash_merchant_number'));

        return ApiResponse::ok([
            'paymentMethods' => array_values(array_filter([
                (bool) config('frabrilike.checkout.cod_enabled') ? PaymentMethod::COD->value : null,
                $merchant !== '' ? PaymentMethod::BKASH->value : null,
            ])),
            'bkashMerchantNumber' => $merchant !== '' ? $merchant : null,
        ], 200, self::NO_STORE);
    }

    /** POST /api/orders: 201 for a new order, 200 with the original order for a replay of the same key. */
    public function store(CreateOrderRequest $request): JsonResponse
    {
        $data = $request->validated();
        $customerId = $request->user('customer')?->customer_id;

        // With no coupon_code key, the code applied on the cart page is the one to revalidate.
        $coupon = array_key_exists('coupon_code', $data) ? $data['coupon_code'] : $request->session()->get(CartCouponService::SESSION_KEY);

        $outcome = $this->orders->createOrder(new CreateOrderCommand(
            $data['idempotency_key'],
            PaymentMethod::from($data['payment_method']),
            $coupon,
            isset($data['delivery_instructions']) && trim($data['delivery_instructions']) !== '' ? trim($data['delivery_instructions']) : null,
            $customerId,
            $customerId === null ? ($data['guest'] ?? []) : null,
            $this->carts->resolve($request, create: false),
        ));

        // The confirmation page opens only for the browser that placed the order (the order number is no credential).
        $request->session()->put('checkout.placed.'.$outcome->order->id, now()->getTimestamp());
        $request->session()->forget(CartCouponService::SESSION_KEY);

        return ApiResponse::ok(OrderPresenter::created($outcome->order), $outcome->replayed ? 200 : 201, self::NO_STORE);
    }

    /** POST /api/orders/{orderNumber}/payment-submission: the bKash Transaction ID and/or screenshot. */
    public function submitPayment(PaymentSubmissionRequest $request, string $orderNumber): JsonResponse
    {
        $this->payments->submit(
            $orderNumber,
            (string) $request->validated('phone_number'),
            $request->validated('transaction_id'),
            $request->file('screenshot'),
        );

        return ApiResponse::ok(['received' => true], 200, self::NO_STORE);
    }
}
