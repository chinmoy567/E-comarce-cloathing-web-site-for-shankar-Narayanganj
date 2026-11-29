<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Makes `admin` the default guard for every back-office route, so $request->user(),
 * Gate checks (`can:`) and the sessions.user_id column all refer to the staff
 * account and never to the (unused) default `web` guard.
 */
final class UseAdminGuard
{
    public function handle(Request $request, Closure $next): Response
    {
        Auth::shouldUse('admin');

        return $next($request);
    }
}
