<?php

namespace App\Support;

use App\Enums\ActorType;
use App\Exceptions\ErrorResponder;
use App\Exceptions\RateLimited;
use App\Services\Audit\AuditLogger;
use App\Services\Auth\LoginThrottle;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\View;
use Illuminate\Support\Str;
use Throwable;

/**
 * The limiter registry (spec 04, 11-security-hardening §11.2/§11.3). Each named limiter
 * is mounted as `throttle:<name>`; thresholds come from config('frabrilike.rate_limits').
 *
 * Account-scoped limiters return TWO limits (identifier, and source IP), so rotating IPs
 * does not escape the per-account budget and a shared IP does not exhaust everyone's.
 * A rejection always looks the same whether or not the identifier exists.
 */
final class RateLimits
{
    public const MESSAGE = 'Too many attempts. Please wait a few minutes and try again.';

    /**
     * name => [request inputs holding the identifier, normalizer, form view re-shown on a web 429].
     */
    private const IDENTIFIERS = [
        'customer-login' => [['phone', 'phone_number'], 'phone', 'storefront.auth.login'],
        'admin-login' => [['user_identifier'], 'lower', 'admin.auth.login'],
        'otp-request' => [['phone', 'phone_number', 'email'], 'phone', null],
        'otp-verify' => [['otp_id', 'phone', 'phone_number', 'email'], 'lower', null],
        'guest-order-lookup' => [['order_number', 'orderNumber'], 'upper', 'storefront.order-lookup'],
        'track-order' => [['tracking_id', 'trackingId', 'tracking_code', 'order_number'], 'upper', 'storefront.track-order'],
    ];

    /** Limiters whose rejections repeat constantly under flood; logged at most once a minute per source. */
    private const LOG_ONCE_PER_MINUTE = ['auth-ceiling', 'public-ceiling'];

    public static function register(): void
    {
        foreach (array_keys(self::IDENTIFIERS) as $name) {
            RateLimiter::for($name, fn (Request $r) => self::limitsFor($name, $r));
        }

        RateLimiter::for('registration', fn (Request $r) => [self::ipLimit('registration', $r)]);
        RateLimiter::for('public-ceiling', fn (Request $r) => [self::ipLimit('public-ceiling', $r)]);

        RateLimiter::for('auth-ceiling', fn (Request $r) => [
            self::limit('auth-ceiling', (int) self::cfg('auth-ceiling', 'max'), self::authenticatedKey($r) ?? 'ip:'.$r->ip()),
        ]);

        RateLimiter::for('coupon-validate', fn (Request $r) => [
            self::limit('coupon-validate', (int) self::cfg('coupon-validate', 'max'), self::authenticatedKey($r) ?? 'session:'.self::sessionId($r)),
            self::ipLimit('coupon-validate', $r),
        ]);

        // Guessing the phone of an order number is the attack here, so one order has its own small budget.
        RateLimiter::for('payment-submission', fn (Request $r) => [
            self::limit('payment-submission', (int) self::cfg('payment-submission', 'max'), 'order:'.Str::upper((string) $r->route('orderNumber'))),
            self::ipLimit('payment-submission', $r),
        ]);

        // The route budget is per staff member. The per-customer budget (max) is spent inside CustomerRiskService, after the
        // checks that cannot reach the provider, so a refused or misconfigured request never costs the customer's budget.
        RateLimiter::for('risk-check', fn (Request $r) => [
            self::limit('risk-check', (int) self::cfg('risk-check', 'ip_max'), self::authenticatedKey($r) ?? 'ip:'.$r->ip()),
        ]);
    }

    /** @return list<Limit> */
    private static function limitsFor(string $name, Request $request): array
    {
        $limits = [self::ipLimit($name, $request)];

        if (($id = self::identifier($name, $request)) !== null) {
            array_unshift($limits, self::limit($name, (int) self::cfg($name, 'max'), 'id:'.$id));
        }

        return $limits;
    }

    private static function ipLimit(string $name, Request $request): Limit
    {
        return self::limit($name, (int) self::cfg($name, 'ip_max'), 'ip:'.$request->ip());
    }

    private static function limit(string $name, int $max, string $key): Limit
    {
        $minutes = max(1, (int) self::cfg($name, 'minutes'));

        return Limit::perMinutes($minutes, max(1, $max))
            ->by($key)
            ->response(fn (Request $request, array $headers) => self::reject($request, $name, (int) ($headers['Retry-After'] ?? $minutes * 60), $key));
    }

    public static function cfg(string $name, string $key, mixed $default = null): mixed
    {
        return config("frabrilike.rate_limits.{$name}.{$key}", $default);
    }

    /** The normalized identifier a limiter keys on, or null when the request carries none. */
    public static function identifier(string $name, Request $request): ?string
    {
        [$inputs, $normalizer] = self::IDENTIFIERS[$name] ?? [[], 'lower'];

        foreach ($inputs as $input) {
            $value = $request->input($input);
            if (is_string($value) && trim($value) !== '') {
                return self::normalize($normalizer, $value);
            }
        }

        return null;
    }

    private static function normalize(string $normalizer, string $value): string
    {
        $value = trim(mb_substr($value, 0, 128));

        if ($normalizer === 'phone') {
            try {
                return Phone::normalize($value);
            } catch (Throwable) {
                return Str::lower($value);
            }
        }

        return $normalizer === 'upper' ? Str::upper($value) : Str::lower($value);
    }

    /**
     * The cache key the throttle middleware keeps for each limit of this request,
     * indexed by the limit's own key ("id:..." / "ip:..."). Used for lockouts and clearing.
     *
     * @return array<string, string>
     */
    public static function counterKeys(string $name, Request $request): array
    {
        $keys = [];
        foreach (self::limitsFor($name, $request) as $limit) {
            $keys[$limit->key] = md5($name.$limit->key);
        }

        return $keys;
    }

    private static function authenticatedKey(Request $request): ?string
    {
        foreach (['admin', 'customer', 'web'] as $guard) {
            if (($user = $request->user($guard)) !== null) {
                return "user:{$guard}:{$user->getAuthIdentifier()}";
            }
        }

        return null;
    }

    private static function sessionId(Request $request): string
    {
        return $request->hasSession() ? $request->session()->getId() : 'none';
    }

    /** A short keyed hash, so repeated attempts on one identifier can be grouped without storing it. */
    public static function hashIdentifier(?string $identifier): ?string
    {
        return $identifier === null ? null : substr(hash_hmac('sha256', $identifier, (string) config('app.key')), 0, 16);
    }

    /**
     * A limit was hit: start (or lengthen) the lockout, log it, and answer with the one
     * generic 429. Always throws, so the controller never runs.
     */
    public static function reject(Request $request, string $name, int $retryAfter, string $limitKey): never
    {
        // Only the budget that was exceeded is locked, so one noisy source never locks an unrelated account.
        if (self::cfg($name, 'backoff')) {
            $retryAfter = app(LoginThrottle::class)->escalate($name, [$limitKey => md5($name.$limitKey)], max($retryAfter, 1));
        }

        self::fail($request, $name, $retryAfter);
    }

    /** An earlier lockout is still running: same answer, no new escalation. */
    public static function rejectLocked(Request $request, string $name, int $retryAfter): never
    {
        self::fail($request, $name, $retryAfter);
    }

    private static function fail(Request $request, string $name, int $retryAfter): never
    {
        self::log($request, $name);

        // The re-shown form never echoes what was typed, so the page is identical for every identifier.
        if ($request->hasSession()) {
            $request->session()->forget('_old_input');
        }

        $form = self::IDENTIFIERS[$name][2] ?? null;
        if ($form !== null && ! ErrorResponder::isApi($request) && ! $request->expectsJson() && View::exists($form)) {
            throw new HttpResponseException(
                response(view($form, ['retryAfter' => $retryAfter])->withErrors(['credentials' => self::MESSAGE]), 429)
                    ->header('Retry-After', (string) $retryAfter),
            );
        }

        throw new RateLimited(self::MESSAGE, [], ['Retry-After' => (string) $retryAfter]);
    }

    private static function log(Request $request, string $name): void
    {
        try {
            $hash = self::hashIdentifier(self::identifier($name, $request));

            if (in_array($name, self::LOG_ONCE_PER_MINUTE, true)
                && ! Cache::add('rl:logged:'.$name.':'.sha1($request->ip().'|'.$hash), 1, 60)) {
                return;
            }

            app(AuditLogger::class)->append([
                'entity_type' => 'rate_limit',
                'action' => 'rate_limit_rejected',
                'actor_type' => ActorType::SYSTEM,
                'new_value' => [
                    'limiter' => $name,
                    'identifierHash' => $hash,
                    'ip' => $request->ip(),
                    'endpoint' => $request->method().' '.($request->route()?->uri() ?? 'unmatched'),
                ],
            ]);
        } catch (Throwable $e) {
            // A logging failure must never turn a 429 into a 500.
            report($e);
        }
    }

    /** Counters in a per-process store protect nothing on shared hosting (spec 04, assumption 1). */
    public static function warnIfUnsafeStore(): void
    {
        if (app()->isProduction() && config('cache.default') === 'array') {
            Log::error('Rate limiting is running on the "array" cache store, which is not shared between PHP processes. Set CACHE_STORE=database.');
        }
    }
}
