<?php

namespace App\Http\Middleware;

use App\Services\Auth\LoginThrottle;
use App\Support\RateLimits;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Mounted as `lockout:<limiter>` just before `throttle:<limiter>` on limiters with
 * back-off. While a lockout from an earlier exhaustion runs, the request is answered
 * with the same generic 429 and never reaches the controller (spec 04).
 */
class EnforceLockout
{
    public function __construct(private readonly LoginThrottle $throttle) {}

    public function handle(Request $request, Closure $next, string $limiter): Response
    {
        $left = $this->throttle->remaining($limiter, RateLimits::counterKeys($limiter, $request));

        if ($left > 0) {
            RateLimits::rejectLocked($request, $limiter, $left);
        }

        return $next($request);
    }
}
