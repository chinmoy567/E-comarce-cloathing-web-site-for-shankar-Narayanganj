<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Makes `customer` the default guard for every storefront web route, so the session
 * handler records sessions.user_id for a signed-in customer (needed to end a customer's
 * other sessions on a password change). Back-office routes override it with UseAdminGuard.
 */
final class UseCustomerGuard
{
    public function handle(Request $request, Closure $next): Response
    {
        Auth::shouldUse('customer');

        return $next($request);
    }
}
