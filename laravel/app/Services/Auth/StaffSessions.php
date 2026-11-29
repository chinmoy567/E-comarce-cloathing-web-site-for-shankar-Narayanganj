<?php

namespace App\Services\Auth;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * Back-office session lifecycle (spec 03, 11-security-hardening §11.7).
 * Sessions are rows in the `sessions` table, so access can be ended at once by
 * deleting rows, instead of waiting for expiry.
 */
final class StaffSessions
{
    public const LOGIN_AT_KEY = 'admin_login_at';

    /** Called right after a successful login. */
    public function markLogin(Request $request): void
    {
        $request->session()->put(self::LOGIN_AT_KEY, now()->getTimestamp());
    }

    public function isPastAbsoluteLimit(Request $request): bool
    {
        $loginAt = $request->session()->get(self::LOGIN_AT_KEY);
        if (! is_int($loginAt)) {
            // Missing or tampered: treat as expired.
            return true;
        }

        return now()->getTimestamp() - $loginAt > (int) config('frabrilike.admin.session_absolute_minutes') * 60;
    }

    /** Sign the current browser out and throw its session away. */
    public function endCurrent(Request $request): void
    {
        Auth::guard('admin')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();
    }

    /** Delete every stored session of a user, optionally keeping one (the current one). */
    public function revokeAll(string $userId, ?string $exceptSessionId = null): int
    {
        return DB::table((string) config('session.table', 'sessions'))
            ->where('user_id', $userId)
            ->when($exceptSessionId !== null, fn ($q) => $q->where('id', '!=', $exceptSessionId))
            ->delete();
    }
}
