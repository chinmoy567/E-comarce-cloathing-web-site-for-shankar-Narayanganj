<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * While must_change_password is true, the only usable pages are the password
 * change itself and logout (02-customer §2.7). Everything else is redirected,
 * or answered 403 PASSWORD_CHANGE_REQUIRED for JSON callers.
 */
final class RequirePasswordChanged
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user('admin');

        if ($user !== null && $user->must_change_password
            && ! $request->routeIs('admin.password.*', 'admin.logout')) {
            if ($request->expectsJson()) {
                return response()->json(['error' => [
                    'code' => 'PASSWORD_CHANGE_REQUIRED',
                    'message' => 'You must change your password before continuing.',
                ]], 403);
            }

            return redirect()->route('admin.password.edit');
        }

        return $next($request);
    }
}
