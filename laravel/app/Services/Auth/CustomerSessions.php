<?php

namespace App\Services\Auth;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/** Storefront session lifecycle (spec 08). Sessions are `sessions` rows, so they can be ended by deleting rows. */
final class CustomerSessions
{
    public function endCurrent(Request $request): void
    {
        Auth::guard('customer')->logout();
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
