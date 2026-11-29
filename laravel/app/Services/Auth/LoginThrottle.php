<?php

namespace App\Services\Auth;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Exponential back-off after a limit is hit (11-security-hardening §11.3, spec 04 assumption 3).
 *
 * The first time a limit is exhausted the lockout lasts the limiter's window; each consecutive
 * exhaustion doubles it, up to RL_BACKOFF_MAX_MINUTES. A successful login clears the account's
 * lockout and its counters. Strikes expire after a day without further hits.
 */
final class LoginThrottle
{
    private const STRIKE_TTL = 86400;

    /**
     * Start or lengthen the lockout on every key and return its length in seconds.
     *
     * @param  array<string, string>  $keys  limit key => counter key
     */
    public function escalate(string $limiter, array $keys, int $windowSeconds): int
    {
        // The configured window (not the live remaining time) is the first lockout, so it is predictable.
        $window = (int) config("frabrilike.rate_limits.{$limiter}.minutes", 0) * 60;
        $base = max($window ?: $windowSeconds, (int) config("frabrilike.rate_limits.{$limiter}.lockout_minutes", 0) * 60);
        $cap = max($base, (int) config('frabrilike.rate_limits.backoff_max_minutes', 60) * 60);

        $seconds = 0;
        foreach (array_keys($keys) as $key) {
            $strikeKey = $this->name('strikes', $limiter, $key);
            Cache::add($strikeKey, 0, self::STRIKE_TTL);
            $strikes = (int) Cache::increment($strikeKey);

            $length = min($base * (2 ** min($strikes - 1, 20)), $cap);
            Cache::put($this->name('lock', $limiter, $key), time() + $length, $length);
            $seconds = max($seconds, $length);
        }

        return $seconds;
    }

    /** Seconds left on the longest lockout among these keys, or 0. */
    public function remaining(string $limiter, array $keys): int
    {
        $left = 0;
        foreach (array_keys($keys) as $key) {
            $until = (int) Cache::get($this->name('lock', $limiter, $key), 0);
            $left = max($left, $until - time());
        }

        return max($left, 0);
    }

    /** A successful sign-in: forget this account's strikes, lockout and counter (never the IP's). */
    public function clearAccount(string $limiter, array $keys): void
    {
        foreach ($keys as $key => $counterKey) {
            if (! str_starts_with($key, 'id:')) {
                continue;
            }
            Cache::forget($this->name('strikes', $limiter, $key));
            Cache::forget($this->name('lock', $limiter, $key));
            RateLimiter::clear($counterKey);
        }
    }

    private function name(string $kind, string $limiter, string $key): string
    {
        return "rl:{$kind}:{$limiter}:".sha1($key);
    }
}
