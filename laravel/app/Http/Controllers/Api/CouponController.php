<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\ErrorResponder;
use App\Http\Controllers\Controller;
use App\Http\Requests\Storefront\CouponCodeRequest;
use App\Services\Coupons\CartCouponService;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * POST /api/coupons/validate: the public preview (10-coupon §8.15a, §8.18). A rejected coupon is
 * `200 { valid: false, message }`, never an HTTP error, so the §8.22 messages are the one channel for
 * customer-facing text. It creates nothing and is never consulted by order creation.
 *
 * /api/cart/coupon (and the plain /cart/coupon form posts) keep the code of a valid coupon on the visitor's cart
 * page; only the code string is kept (CartCouponService).
 */
final class CouponController extends Controller
{
    public function __construct(private readonly CartCouponService $coupons) {}

    public function validate(CouponCodeRequest $request): JsonResponse
    {
        return ApiResponse::ok($this->coupons->preview($request, $request->validated('code'))->toResponse(), 200, ['Cache-Control' => 'no-store, private']);
    }

    public function apply(CouponCodeRequest $request): JsonResponse|RedirectResponse
    {
        $result = $this->coupons->apply($request, $request->validated('code'));

        if (! ErrorResponder::isApi($request)) {
            return redirect()->route('cart')->with($result->valid ? 'status' : 'coupon_error', $result->message);
        }

        return ApiResponse::ok($result->toResponse(), 200, ['Cache-Control' => 'no-store, private']);
    }

    public function remove(Request $request): JsonResponse|RedirectResponse
    {
        $this->coupons->remove($request);

        if (! ErrorResponder::isApi($request)) {
            return redirect()->route('cart')->with('status', 'Coupon removed.');
        }

        return ApiResponse::ok(['removed' => true], 200, ['Cache-Control' => 'no-store, private']);
    }
}
