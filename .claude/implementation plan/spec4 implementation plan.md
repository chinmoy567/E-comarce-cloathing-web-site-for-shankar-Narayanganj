# Implementation Plan — Spec 04: Rate Limiting, Abuse Protection, Security Hardening

Builds the Laravel limiter registry, the 429 contract, rejection logging, the hardening middleware, and the shared security helpers (`UploadValidator`, `HtmlSanitizer`, `SafeHttp`, URL rule) that later slices reuse.

Spec: `.claude/implementation specs/04-rate-limiting-and-security-hardening.md`. Reference implementation: `backend/src/config/rateLimits.ts`, `middleware/rateLimit.ts`, `lib/rateLimiterStore.ts`, `lib/uploadValidation.ts`, `lib/sanitizeHtml.ts`, `lib/safeFetch.ts`, `lib/urlValidation.ts`.

## Confirmed decisions

- **Limiter store: Laravel `database` cache store.** The cPanel host has no Redis and runs each request in a separate PHP process, so an in-memory store is never safe (this replaces the old `memory`/`redis` switch).
- **Env names kept** (`RL_*`) so thresholds carry over unchanged.
- **CSP** allows only `connect.facebook.net` / `www.facebook.com` for the Meta Pixel; images are same-origin, so no storage host is needed.

## 1. Dependencies

`symfony/html-sanitizer` (sanitizer). Laravel's HTTP client (Guzzle) is already present.

## 2. Migration

None. Counters live in the `cache` table (spec 01). Security events are read through `AuditLog::scopeSecurityEvents()` instead of a database view.

## 3. Config

`config/frabrilike.php` → `rate_limits` (one entry per limiter: max, window, lockout), read from `RL_*` env vars.

## 4. Limiters

`AppServiceProvider::boot()` registers `RateLimiter::for()` for `customer-login`, `admin-login`, `otp-request`, `otp-verify`, `registration`, `guest-order-lookup`, `track-order`, `coupon-validate`, `risk-check`, `auth-ceiling`, `public-ceiling`. Composite limiters return two `Limit`s (`id:` and `ip:` keys). Identifiers are normalized (`Phone::normalize`, lower-cased user id, upper-cased order number). The shared `->response()` callback returns the generic 429 body with `Retry-After`, strips `X-RateLimit-*`, and appends an `audit_logs` row (`rate_limit_rejected`, hashed identifier). `App\Services\Auth\LoginThrottle` adds exponential back-off for the two login limiters.

## 5. Mounting

`public-ceiling` as global middleware; `throttle:admin-login` on `POST /admin/login`; `throttle:auth-ceiling` on the authenticated route groups. Later specs mount the rest.

## 6. Hardening completions

`.htaccess` HTTPS redirect + `URL::forceScheme('https')`; `SecurityHeaders` with HSTS, CSP (nonce), nosniff, frame-ancestors, Referrer-Policy; `LimitRequestBody` parameterized for upload routes; outbound timeouts below `max_execution_time`; startup error if `CACHE_STORE=array` in production.

## 7. Reusable security helpers (new files)

`app/Support/UploadValidator.php` (finfo content sniffing, allowlist, size), `app/Support/HtmlSanitizer.php`, `app/Support/SafeHttp.php` (HTTPS only, host allowlist from provider base URLs, private/loopback rejection, timeouts, no off-allowlist redirects), `app/Rules/StorefrontOrHttpsUrl.php`.

## 8. Pagination registry audit

A test walks `Route::getRoutes()` and asserts every list route uses the `PageSize` rule / a paginator.

## 9. Frontend (minimal)

`resources/js/api.js` and the Blade form error partial show one 429 message with a `Retry-After` countdown and disable submit meanwhile. No browser-side limiting.

## 10. Tests (`tests/spec-04-security/`)

The spec's 14 tests: under/over-limit pairs for `admin-login`, `auth-ceiling`, `public-ceiling`; composite keying; non-enumerating 429; `Retry-After`; hashed rejection logging; env-configurability; Track Order ≠ guest lookup; no partial write; upload validation; sanitizer; SSRF guard; headers; shared store across two app instances; pagination registry. Thresholds lowered with `config()->set()`, time moved with `$this->travel()`.

## Open decisions to confirm before implementation

1. **Cloudflare in front or not** (spec 23 O-5) — decides the `TrustProxies` list that `$request->ip()` relies on.
2. **Alerting on security events** — a scheduled command emailing the Admin above a threshold is the default; confirm the recipient address.

## Implementation order

Config → limiters + response callback → LoginThrottle → mounting → headers/HTTPS → helpers → pagination test → frontend message → tests.

## Verification

```bash
php artisan test --testsuite=spec04
curl -I https://<staging-host>/            # HSTS, CSP, nosniff, Referrer-Policy present
```
