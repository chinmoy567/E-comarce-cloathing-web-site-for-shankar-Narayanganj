<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Symfony\Component\HttpFoundation\Response;

/**
 * A coupon code on POST /api/checkout/validate is a coupon-validity oracle, exactly like POST /api/coupons/validate,
 * so it meets the same coupon-validate limiter (10-coupon 8.28, spec 21). Without it, guessing codes would be bounded
 * only by the general public ceiling. A request with no code is not affected.
 */
final class LimitCouponGuessing
{
    public function __construct(private readonly ThrottleRequests $throttle) {}

    public function handle(Request $request, Closure $next): Response
    {
        $code = $request->input('couponCode');

        if (! is_string($code) || trim($code) === '') {
            return $next($request);
        }

        return $this->throttle->handle($request, $next, 'coupon-validate');
    }
}
