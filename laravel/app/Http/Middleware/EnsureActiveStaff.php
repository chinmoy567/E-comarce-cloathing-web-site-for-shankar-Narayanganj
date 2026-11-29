<?php

namespace App\Http\Middleware;

use App\Services\Auth\StaffSessions;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Runs after auth:admin on every back-office request (spec 03):
 *  - an account deactivated since login is signed out at once (§11.7);
 *  - a session older than the absolute limit is signed out even if still in use.
 */
final class EnsureActiveStaff
{
    public function __construct(private readonly StaffSessions $sessions) {}

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user('admin');

        if ($user !== null && (! $user->is_active || $this->sessions->isPastAbsoluteLimit($request))) {
            $this->sessions->endCurrent($request);

            if ($request->expectsJson()) {
                return response()->json(['error' => ['code' => 'UNAUTHORIZED', 'message' => 'Authentication required.']], 401);
            }

            return redirect()->route('admin.login');
        }

        return $next($request);
    }
}
