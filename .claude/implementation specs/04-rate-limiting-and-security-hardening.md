# 04 — Rate Limiting, Abuse Protection, and Cross-Cutting Security Hardening

## Goal

After this slice the Laravel application has one configurable rate-limiting mechanism, keyed per endpoint by account/identifier plus source IP, returning `429` with `Retry-After` and a message that never reveals whether an identifier exists; every rejection is logged for review. The named limiters required by the §11.3 matrix exist and are mounted where their endpoints already exist (admin login, admin refresh, plus the general authenticated and public ceilings); limiters for endpoints not yet built are defined here by name so later specs mount them instead of inventing their own. This slice also completes the transport/header/validation hardening baseline so no later spec has to re-derive it.

## Requirement references

- `11-security-hardening.md` §11.2 — server-side in Laravel only; a store shared by every PHP process (database cache store; Redis is not available on the host); keyed by account/customer identifier **plus** source IP, not IP alone; `429` + `Retry-After`; response body must not leak whether the identifier exists; all rejections logged with identifier, IP, endpoint, timestamp.
- `11-security-hardening.md` §11.3 — the endpoint rate-limit matrix (login; OTP request; OTP verify; guest order lookup; public Track Order; risk-check trigger; coupon apply; registration; admin/manager login; general authenticated per-account ceiling ~100 req/min; general public per-IP ceiling ~60 req/min), all env-configurable.
- `11-security-hardening.md` §11.4 — request body size limits; timeouts; no synchronous heavy work in the request path; **pagination mandatory on every list endpoint**; CDN/WAF at the edge (deployment, not application code).
- `11-security-hardening.md` §11.5 — HTTPS/HSTS, security headers, same-origin (no CORS allowance), cookie flags and CSRF.
- `11-security-hardening.md` §11.6 — explicit input schema on every endpoint; parameterized DB access; upload content-type validation; output escaping/sanitization on both layers.
- `11-security-hardening.md` §11.9 — `composer audit` / `npm audit` (build-time packages) and dependency updates; secrets only in env; centralized logging of auth failures, rate-limit rejections, and 4xx/5xx spikes with alerting; regular backups with a tested restore before launch.
- `02-customer.md` §2.5 — the reference thresholds this file's matrix points at: OTP expires in 10 minutes, single-use, max 3 OTP requests per account per 15 minutes, max 5 incorrect attempts per issued OTP; §2.4 reuses this approach for login; these are configurable business parameters.
- `02-customer.md` §2.9.7 — guest order lookup rate-limited per Order Number and per source IP with temporary lockout.
- `04-courier-shipment.md` §4.16 — Track Order is separately, independently rate-limited from guest order lookup.
- `09-fraud-risk-check.md` §7.6 — fresh risk checks limited using the same OTP-style approach, keyed per customer.
- `10-coupon-discount.md` §8.28 — `POST /api/coupons/validate` (JSON route used by the checkout page) rate-limited per source IP and, where available, per customer, to block coupon-code brute-forcing.
- `06-rbac.md` §5.15 rule 10 — rate-limit rejections logged consistently with the audit-logging approach.
- Skills: `security` §9 (rate limiting & abuse resistance), §6 (input validation & injection), §10 (headers/CORS/cookies); `backend` §9; `database` §6 (pagination).

## Depends on

- **01** — Laravel app with the reserved limiter position in the middleware groups, exception taxonomy (`RateLimited` → 429 `RATE_LIMITED`), Form Requests, pagination, logging, config, security-header/body-limit baseline.
- **02** — `audit_logs` for security-event logging; `Phone::normalize` for identifier keying.
- **03** — admin login route to mount the first named limiters on; `auth:admin` supplying `$request->user('admin')->id` for per-account keying.

## Scope

**In scope**

- Named, env-configurable limiters registered with `RateLimiter::for()` in `AppServiceProvider`, used as `throttle:<name>` middleware, plus a `LoginThrottle` service for exponential back-off.
- Key-derivation helper producing the documented composite keys (identifier + IP) per limiter.
- `429` responses with `Retry-After`, a generic body, and structured rejection logging.
- Mounting the limiters that have routes today: admin login, the general authenticated ceiling, the general public ceiling.
- Defining — by name, key, and default threshold — the limiters for endpoints built later, so specs 08, 10, 11, 13, 15, and 16 mount an existing limiter rather than authoring one.
- A security middleware audit: confirming and completing `SecurityHeaders` (CSP, HSTS), the HTTPS redirect, no-CORS, cookie flags, body limits, and execution-time limits.
- A reusable upload-validation helper (content-sniffed MIME + size + extension allowlist) that specs 06 and 11 use.
- A reusable HTML/rich-text sanitizer used by specs 05, 13, and 17.
- An SSRF-safe outbound HTTP helper (`App\Support\SafeHttp`, on Laravel's HTTP client) used by every external-provider call in specs 14, 16, and 18.
- Security logging + an `AuditLog::securityEvents()` scope over `audit_logs` for the operational alerting §11.9 requires.
- Dependency hygiene: `composer audit` and `npm audit` in CI, `composer.lock` and `package-lock.json` committed.

**Out of scope / deferred**

- The endpoints being limited that do not exist yet — each is mounted by its own spec.
- CDN/WAF, web-server timeouts, TLS (AutoSSL / Cloudflare) — §11.4 and §11.9 classify these as infrastructure/deployment requirements, not application code. They are in spec 23 §10's deployment checklist. Backups are the `db:backup` command in spec 23 §10.
- Queueing of heavy work (§11.4) — the database queue drained by the cron scheduler exists from spec 01; specs 18 and 20 use it. The rule is recorded as a constraint later specs must respect, not a component built here.

## Database changes

No migration. Rate-limit counters live in Laravel's `cache` table (database cache store, created in spec 01; see Open questions 1). Instead of a database view, the `AuditLog` model gets a read-only scope:

```php
public function scopeSecurityEvents(Builder $q): Builder
{
    return $q->whereIn('action', ['auth_failure', 'rate_limit_rejected', 'csrf_failure', 'permission_denied']);
}
```

This gives §11.9's "centralized logging captures authentication failures, rate-limit rejections, and 4xx/5xx spikes" a queryable surface without a second logging store. The underlying rows are appended through spec 02's append-only `AuditLogger`.

## Backend work

### Limiter registry (`app/Providers/AppServiceProvider.php`, `config/frabrilike.php` → `rate_limits`)

One registry maps a limiter name to its key strategy, window, and maximum. Each is a `RateLimiter::for('<name>', fn (Request $r) => [Limit::perMinutes(...)->by(...), ...])` definition returning one or two `Limit`s, and routes use `throttle:<name>`. Every value is read from env with the documented default, per §11.3's "configurable business/operational parameters (env-driven), not fixed architecture."

| Limiter name | Applies to | Key | Default | Env | PRD |
| --- | --- | --- | --- | --- | --- |
| `customer-login` | `POST /auth/login` (spec 08) | phone + IP | 5 / 15 min, exponential backoff after repeated failures | `RL_CUSTOMER_LOGIN_*` | §2.4/2.5, §11.3 |
| `admin-login` | `POST /admin/login` (spec 03) | userIdentifier + IP | 5 / 15 min, same mechanism, **no back-office exemption** | `RL_ADMIN_LOGIN_*` | §11.3 |
| `otp-request` | `POST /auth/forgot-password` (spec 08) | account + IP | **3 / 15 min** | `RL_OTP_REQUEST_*` | §2.5 (explicit) |
| `otp-verify` | `POST /auth/verify-otp` (spec 08) | issued OTP id + IP | **5 incorrect attempts per issued OTP**, then the OTP is invalidated | `RL_OTP_VERIFY_*` | §2.5 (explicit) |
| `registration` | `POST /auth/register` (spec 08) | IP | 5 / hour | `RL_REGISTRATION_*` | §11.3 (new in that file) |
| `guest-order-lookup` | `POST /orders/lookup` (spec 15) | order number + IP, temporary lockout | 5 / 15 min, 30 min lockout | `RL_GUEST_LOOKUP_*` | §2.9.7 |
| `track-order` | `POST /track-order` (spec 15) | tracking identifier + IP | 10 / 15 min — **a separate limiter** from `guest-order-lookup` | `RL_TRACK_ORDER_*` | §4.16 (explicitly separate) |
| `coupon-validate` | `POST /api/coupons/validate` (spec 10) | customer-or-session + IP | 10 / 10 min | `RL_COUPON_VALIDATE_*` | §8.28 |
| `risk-check` | `POST /admin/orders/{orderNumber}/risk-check` (spec 16) | customer id + actor | 3 / 15 min | `RL_RISK_CHECK_*` | §7.6 |
| `auth-ceiling` | every authenticated route | authenticated user id | **100 req/min** | `RL_AUTH_CEILING_*` | §11.3 |
| `public-ceiling` | every public route | IP | **60 req/min** | `RL_PUBLIC_CEILING_*` | §11.3 |

The three bolded values (3 per 15 min, 5 attempts, 100/min, 60/min) are the ones the PRDs state numerically; the rest are defaults chosen to match the stated *approach*, and §11.1 makes the feature file authoritative for its own thresholds — so when spec 08 or 15 mounts a limiter, it uses the value its own PRD section gives.

**Key derivation.** §11.2 requires "account/customer identifier + source IP, not IP alone, so a single attacker can't rotate IPs to bypass a per-account limit, and a shared IP doesn't lock out unrelated legitimate customers." Each composite limiter therefore returns **two** `Limit` objects (Laravel enforces all of them) and rejects if *either* is exceeded: one `->by('id:'.$identifier)` (survives IP rotation) and one `->by('ip:'.$request->ip())` (bounds a single source). A limiter keyed only on IP (`registration`, `public-ceiling`) has one limit.

Identifiers are normalized before keying — phone via `Phone::normalize`, user identifier lower-cased, order number upper-cased — so casing or formatting variants cannot multiply an attacker's budget.

**Source IP** is `$request->ip()`. It honours `X-Forwarded-For` / `CF-Connecting-IP` only when `TrustProxies` is configured with the real proxy's addresses (Cloudflare's published ranges if Cloudflare is in front, spec 23 O-5). With no proxy configured, the socket address is used. A spoofable client header is never trusted as the key.

**Response.** On rejection, the `throttle` middleware's response callback (`Limit::response()`) produces:

```http
HTTP/1.1 429 Too Many Requests
Retry-After: 900
```
```json
{ "error": { "code": "RATE_LIMITED", "message": "Too many requests. Please try again later." }, "requestId": "…" }
```

The same body is returned regardless of whether the account, order number, or identifier exists (§11.2). No remaining-attempt count, no window detail, and no identifier echo appears in the body. `X-RateLimit-Remaining` headers are removed. For Blade form routes the same rule applies: the form is re-shown with the single generic message and the `Retry-After` countdown.

**Logging.** Every rejection appends an `audit_logs` row with `action = 'rate_limit_rejected'`, `actor_type = 'SYSTEM'`, and `new_value = { limiter, identifierHash, ip, endpoint }`. The identifier is stored **hashed**, not in plaintext — §11.2 requires the rejection be logged for review, while `database` skill §4 forbids duplicating PII into logs; hashing satisfies both, since operations can still group repeated attempts on one identifier.

### Hardening middleware completion

- **HTTPS/HSTS (§11.5).** In production, `.htaccess` redirects `http` → `https` before PHP runs, `URL::forceScheme('https')` makes generated URLs HTTPS, and `SecurityHeaders` sets `Strict-Transport-Security: max-age=31536000; includeSubDomains`. Disabled in local development.
- **CSP (§11.5).** One explicit policy in `SecurityHeaders`: `default-src 'self'`; `img-src 'self' data: https://www.facebook.com` (Pixel noscript image); `connect-src 'self' https://connect.facebook.net https://www.facebook.com`; `script-src 'self' 'nonce-<per-request>' https://connect.facebook.net` (Meta Pixel, spec 18; inline Pixel bootstrap and JSON-LD use the nonce via `Vite::useCspNonce()`); `frame-ancestors 'none'`; `object-src 'none'`. Product images are served from the same origin (`/storage/...`), so no storage host is needed. Any later spec needing a new origin edits this one policy.
- **Execution time (§11.4).** PHP `max_execution_time` (set in cPanel / `.user.ini`, e.g. 30 s) ends a request that runs too long. Every outbound HTTP call sets a timeout well below it, so a slow provider cannot hold a PHP worker. The web-server-level timeout remains a deployment requirement.
- **Body limits (§11.4).** `LimitRequestBody` keeps the global 100 KB. Upload routes use `LimitRequestBody:6144` (KB) for the separately-bounded limit in specs 06 and 11, and PHP's `upload_max_filesize`/`post_max_size` are the outer bound.

### Reusable security helpers

**`App\Support\UploadValidator`** (§11.6, used by specs 06 and 11):

```php
UploadValidator::validate(UploadedFile $file, array $allowedMimeTypes, int $maxBytes): array
// e.g. ['image/jpeg','image/png','image/webp'] → returns ['mime' => ..., 'extension' => ...]
```
Uses `finfo` (`$file->getMimeType()` reads the real content, not the client header) and rejects when it disagrees with the declared `Content-Type` or the extension — §11.6 requires validation "by actual content/MIME type (not just file extension)." SVG and HTML are never in an allowlist, since `security` skill §6 flags uploaded SVG/HTML as a stored-XSS vector. Filenames are replaced with a generated UUID before storage (`Str::uuid()`); the caller's filename (`getClientOriginalName()`) is never used as a storage path. The matching Form Request rule is `['required', 'file', 'mimetypes:image/jpeg,image/png,image/webp', 'max:<KB>']`, and the validator above is the second, content-based check.

**`App\Support\HtmlSanitizer`** (§11.6, used by specs 05, 13, 17): wraps `symfony/html-sanitizer` and sanitizes rich text server-side **before storage** on a strict allowlist of tags and attributes, stripping `script`, `style`, event handlers, and `javascript:` URLs. §11.6 requires input validation and output escaping both, so Blade escapes every other value with `{{ }}` and prints only sanitized HTML with `{!! !!}` — neither step assumes the other did it.

**`App\Support\SafeHttp`** (`security` skill §6 SSRF, used by specs 14, 16, 18): a factory around `Http::` (Laravel HTTP client / Guzzle) for outbound calls to external providers. Only `https:`; only hosts on a configured allowlist built from the providers' base-URL env vars; resolved addresses rejected if private/loopback/link-local; fixed `connectTimeout()` and `timeout()`; a bounded response size; `withoutRedirecting()` (or redirects re-checked against the allowlist). Provider credentials are attached by the caller and are never logged by the wrapper.

**`App\Rules\StorefrontOrHttpsUrl`** (§13.13, used by spec 17): validates a `cta_url` as either a relative storefront path or an `https:` URL on an allowed host.

### Mounting in this slice

```text
global:  AssignRequestId → SecurityHeaders → LimitRequestBody
         → ThrottleRequests:public-ceiling (global middleware, keyed by IP)
routes:  POST /admin/login            + throttle:admin-login (+ LoginThrottle back-off)
         every auth:admin / auth:customer route group + throttle:auth-ceiling
fallback: Route::fallback() → 404 (still counted by public-ceiling)
```

`public-ceiling` is registered as global middleware so it also bounds unmatched paths — §11.4's "baseline DoS backstop."

### Pagination audit (§11.4)

A test walks `Route::getRoutes()` and asserts that every list route (marked by a `lists` route default/attribute) uses the shared `PageSize` rule and returns a paginated envelope or a `LengthAwarePaginator` to its view. §11.4 states pagination is mandatory on *every* list endpoint (products, orders, customers, coupons); this check is added now so a later spec cannot ship an unbounded list.

### Dependency hygiene (§11.9)

- `composer.lock` and `package-lock.json` committed; `composer audit` and `npm audit --audit-level=high` run in CI and fail the build on a high/critical advisory.
- A documented Dependabot (or equivalent) configuration for Composer and npm (npm packages are build-time only: Vite, Tailwind, Alpine.js).

## Frontend work

Minimal, and only what the backend behaviour forces:

- The `resources/js/api.js` helper (spec 01) and the Blade form error partial both recognize `429` / `RATE_LIMITED` and surface a single English message — "Too many attempts. Please wait a few minutes and try again." — using `Retry-After` for a countdown where a form is involved. It never displays a raw backend error (`frontend` skill §10).
- Forms whose endpoints are rate-limited (admin login now; customer login, OTP, order lookup, Track Order, coupon apply later) disable their submit button while a `Retry-After` countdown is active, so the UI does not encourage hammering a locked endpoint. This is UX only — the backend limiter is the control.
- No browser-side rate limiting is implemented; §11.2 is explicit that limiting is never in the frontend or relied upon as client-side validation only.

## Security requirements

This slice *is* the cross-cutting security slice; the requirements it enforces are listed above. The points that later specs must not undo:

- Rate limiting lives in Laravel only, never in Blade/Alpine.js, and never as client-side validation (§11.2).
- The limiter store must be shared by every PHP process (§11.2). On shared hosting every request may be a separate process, so the `array` store would silently under-protect. `CACHE_STORE=database` is required in production, and the app logs a startup error if the cache store is `array` while `APP_ENV=production`.
- Limits are composite (identifier + IP), never IP alone, for account-scoped flows (§11.2).
- A `429` body never differentiates an existing from a non-existent identifier (§11.2) — this is the same non-enumeration rule other endpoints apply to their own responses (§2.9.7, §4.16, §8.22).
- No cross-origin access is granted; no wildcard on any endpoint (§11.5).
- Upload validation is content-based, never extension-based (§11.6).
- Rich text is sanitized server-side before storage, not only escaped at render (§11.6).
- Outbound provider calls go through `SafeHttp`; no controller or service fetches a caller-supplied URL directly (`security` skill §6).
- No endpoint returns an unbounded list (§11.4).

## Data integrity / idempotency

Rate limiting does not write business data, but two properties matter downstream:

- A `429` is returned **before** the controller runs, so a rejected request performs no partial write — an attacker cannot use limiter rejection to leave half-applied state.
- Limiter counters are advisory and independent of business idempotency: specs 11 (order idempotency key) and 14 (the `CREATING` shipment lock) must not rely on rate limiting to prevent duplicates. Rate limiting bounds volume; idempotency keys and state locks prevent duplication. Both are required.

## Acceptance criteria

1. Six failed `POST /admin/login` attempts for the same `userIdentifier` return `429` on the sixth with a `Retry-After` header.
2. The `429` body is byte-identical whether the `userIdentifier` exists or not.
3. After exhausting the per-identifier budget, the same identifier from a **different** IP is still rejected (identifier counter survives IP rotation).
4. After exhausting the per-IP budget with several identifiers, a fresh identifier from that IP is rejected, while the same fresh identifier from a different IP succeeds (§11.2's shared-IP and rotation cases both hold).
5. Each `429` appends one `audit_logs` row with `action = 'rate_limit_rejected'`, and `AuditLog::securityEvents()->get()` returns it. The stored identifier is a hash, not the raw phone/user ID.
6. Exceeding 60 requests/minute from one IP to a public route returns `429`, including on a path that matches no route.
7. Exceeding 100 requests/minute as one authenticated user returns `429`.
8. Booting with `CACHE_STORE=array` and `APP_ENV=production` logs an explicit error naming the shared-store risk.
9. Every threshold above changes behaviour when its env var changes, with no code edit.
10. A production-mode `http` request is redirected to `https`; responses carry `Strict-Transport-Security`, `Content-Security-Policy`, `X-Content-Type-Options: nosniff`, and `Referrer-Policy`.
11. `UploadValidator` rejects a `.png`-named file whose bytes are a PHP script, rejects an SVG, and accepts a real JPEG under the size cap.
12. `HtmlSanitizer::clean('<p onclick="x()">hi</p><script>y()</script>')` returns `<p>hi</p>`.
13. `SafeHttp` refuses `http://169.254.169.254/…` and a non-allowlisted host; an allowlisted `https` host succeeds (`Http::fake()`).
14. Every outbound provider call is configured with a timeout lower than `max_execution_time` (asserted on the `SafeHttp` defaults).
15. The route-registry test passes: every list route uses the shared pagination convention.
16. `composer audit` and `npm audit --audit-level=high` pass in CI.
17. A rate-limited login attempt performs no database write other than the rejection audit row (and the cache counter) — the failed-attempt path never reaches the login service.

## Tests required

Per the `test` skill §4 ("for each endpoint in the 11.3 matrix, a test that exceeds the documented limit and asserts a 429, and a test just under the limit that succeeds"). Tests use a lowered threshold via `config()->set(...)` and `$this->travel()` rather than real-time waits. Folder `tests/spec-04-security/`.

1. **Under-limit succeeds / over-limit 429** for each limiter that has a route in this slice (`admin-login`, `auth-ceiling`, `public-ceiling`). Each later spec adds the same pair for the limiter it mounts.
2. **Composite keying** (§11.2) — identifier budget survives IP rotation; IP budget bounds an attacker cycling identifiers; a legitimate second user behind the same NAT IP is not locked out by another user's per-account exhaustion.
3. **Non-enumeration on 429** (§11.2) — identical body for existing vs. non-existent identifier. This is the rule most likely to regress when someone adds a "helpful" error message.
4. **`Retry-After` present and consistent** with the configured window.
5. **Rejection logging** (§11.2, §5.15 rule 10) — the audit row exists, contains limiter/endpoint/IP, and stores the identifier hashed rather than in plaintext.
6. **Env-configurability** (§11.3) — changing the env value changes the enforced threshold with no code change.
7. **Track Order and guest lookup are independent limiters** (§4.16) — exhausting one does not affect the other. Asserted at the registry level now, and again functionally in spec 15.
8. **No partial write on rejection** — a `429`ed request leaves no business-table row.
9. **Upload validation** (§11.6) — content/extension mismatch rejected; SVG rejected; oversize rejected; valid image accepted.
10. **HTML sanitization** (§11.6) — script tags, event handlers, and `javascript:` URLs stripped before storage.
11. **SSRF guard** — private/loopback/link-local targets and non-allowlisted hosts rejected; redirect to an off-allowlist host not followed.
12. **Security headers** (§11.5) — CSP, HSTS, nosniff, Referrer-Policy present; no `Access-Control-Allow-Origin` for a foreign origin.
13. **Shared store** — counters written by one application instance are seen by a second instance using the same database (two app containers in the test).
14. **Pagination registry** (§11.4) — the assertion that no route returns an unbounded array.

## Open questions / assumptions

1. **Limiter store — DECIDED.** The host is one shared cPanel server with no Redis (spec 23 §1). Every request may run in a separate PHP process, so an in-process store is never safe. *Decision:* Laravel's `database` cache store (`cache` table) for all limiters, which every process shares. Under very high request rates the counter writes add database load; that is acceptable at this site's scale and is the cost of having no Redis.
2. **Undefined thresholds.** §11.3 gives exact numbers only for OTP (3 per 15 min), OTP verify (5 attempts), and the general ceilings (100/min, 60/min). Login, guest lookup, Track Order, coupon validate, registration, and risk check are described by approach only. *Assumption:* the defaults tabulated above, all env-overridable per §11.3's "configurable… may be tuned after launch."
3. **"Exponential backoff after repeated failures"** (§11.3, login row) is named but not parameterized. *Assumption:* after the window limit is hit, the lockout doubles per consecutive exhausted window up to a configured maximum (default 60 min), reset on a successful login. The mechanism is env-configurable.
4. **Trusted-proxy configuration.** §11.4 places a CDN/WAF in front of the origin, which makes the socket IP the CDN's. *Assumption:* `TrustProxies` is configured with exactly the CDN's IP ranges (or nothing, if no CDN is used); a misconfiguration would let a client spoof its key via `X-Forwarded-For`. **Flagged as a deployment-time correctness requirement**, not something application code can verify on its own.
5. **`security_events` as a scope.** §11.9 asks for centralized logging with alerting. *Assumption:* Laravel's daily log files plus the `AuditLog::securityEvents()` scope (shown on the admin audit-log page), with a scheduled command that emails the Admin when rejections or 5xx counts exceed a configured threshold. Shared hosting has no log aggregator, so this is the practical baseline. A dedicated log-shipping component would be speculative infrastructure beyond what §11.10 scopes.
6. **Backups and restore rehearsal** (§11.9). The `db:backup` command (daily `mysqldump` from cron, copied off the server) is specified in spec 23 §10. "Restore is tested at least once before launch" stays an operational task on the pre-launch checklist.
