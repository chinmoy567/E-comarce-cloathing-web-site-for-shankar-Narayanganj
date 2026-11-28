# Requirements — Security Hardening, Rate Limiting & DoS Protection

> Part of the requirements set — see [01-overview.md](01-overview.md) for the index. This file is cross-cutting: it applies to every endpoint in [02-customer.md](02-customer.md), [03-payment-order.md](03-payment-order.md), [04-courier-shipment.md](04-courier-shipment.md), [05-admin-operations.md](05-admin-operations.md), [06-rbac.md](06-rbac.md), [09-fraud-risk-check.md](09-fraud-risk-check.md) and [10-coupon-discount.md](10-coupon-discount.md), rather than introducing a new feature area of its own.

## 11. Security Hardening

### 11.1 Purpose

This file consolidates the security, rate-limiting, and abuse/DoS-prevention rules that must hold across the whole backend, so they are specified once instead of being re-derived per feature. Where an earlier file already defines a rate limit for a specific flow (e.g. OTP in Section 2.5, order lookup in Section 2.9.7, risk-check triggers in Section 7.6), that file remains authoritative for the numeric thresholds of that flow — this file defines the shared mechanism and the endpoints not otherwise covered.

### 11.2 Rate Limiting — Mechanism

- All rate limiting is enforced **server-side in the Laravel application** (route middleware / `RateLimiter`), never in Blade or Alpine.js, and never relied upon as client-side validation only.
- The limiter must be backed by a store that every PHP process shares. On shared hosting each request can run in a separate PHP process, so an in-memory (`array`) store is never acceptable. Use Laravel's `database` cache store (or `file`, since the site runs on one server). Redis is not available on the target host.
- Limits are keyed by a combination appropriate to the endpoint — typically **account/customer identifier + source IP** — not IP alone, so a single attacker can't rotate IPs to bypass a per-account limit, and a shared IP (office, NAT, mobile carrier) doesn't lock out unrelated legitimate customers.
- When a limit is exceeded, the API responds with HTTP `429 Too Many Requests` and a `Retry-After` header. The response body must not leak whether the underlying identifier (email, phone, order number) exists — same generic message whether the account exists or not.
- All rate-limit rejections are logged (identifier, IP, endpoint, timestamp) for later review, consistent with the audit-logging approach in Section 5.15 rule 10.

### 11.3 Endpoint Rate-Limit Matrix

| Endpoint / flow | Limit approach | Reference |
| --- | --- | --- |
| Login | Per-account + per-IP, exponential backoff after repeated failures | Section 2.4/2.5 |
| Forgot password / OTP request | Max 3 requests per account per 15-minute window | Section 2.5 |
| OTP verify | Max 5 incorrect attempts per issued OTP | Section 2.5 |
| Guest order lookup (Order Number + Phone) | Capped attempts per order number & per source IP, temporary lockout | Section 2.9.7 |
| Public Track Order | Separate limiter from guest lookup, own thresholds | Section 4.16 |
| Customer risk-check trigger | Same OTP-style limiting approach, keyed per customer | Section 7.6 |
| Coupon code apply at checkout | Capped attempts per session/customer + per-IP per time window, to block coupon-code brute-forcing/guessing | Section 10.x |
| Registration | Per-IP limit on account-creation requests, to block mass fake-account creation | New — this file |
| Admin/Manager login | Same mechanism as customer login (2.4/2.5); no exemption for back-office accounts | New — this file |
| All other authenticated API routes | A general per-account request-rate ceiling (e.g. default 100 req/min, configurable) as a backstop against compromised-token abuse or runaway client bugs | New — this file |
| All public/unauthenticated API routes | A general per-IP request-rate ceiling (e.g. default 60 req/min, configurable) as a baseline DoS backstop | New — this file |

Thresholds above are configurable business/operational parameters (env-driven), not fixed architecture, consistent with the approach in Section 2.5 — they may be tuned after launch without changing the underlying mechanism.

### 11.4 DoS / DDoS Mitigation

- **Edge/network layer:** production deployment sits behind a CDN/WAF (e.g. Cloudflare) that absorbs volumetric (L3/L4) attacks and caches static assets/images before they reach the origin. This is an infrastructure/deployment requirement, not application code.
- **Request size limits:** the application enforces a maximum request body size (PHP `post_max_size` / `upload_max_filesize` set through cPanel or `.user.ini`, plus a small-body middleware check, e.g. 100 KB for ordinary form/JSON requests), with a larger, separately-bounded limit only for the specific upload endpoints that need it (e.g. bKash payment screenshot upload, product image upload), which are additionally restricted by file type and size (Section 5, Storage).
- **Timeouts:** the hosting layer (the cPanel web server and PHP `max_execution_time`) enforces connection and request timeouts to mitigate slow-request (e.g. Slowloris-style) attacks; the origin does not hold connections open indefinitely.
- **No synchronous heavy work in the request path:** operations such as image processing, report/export generation, or bulk email must not run synchronously inside an HTTP request handler in a way that a burst of requests can exhaust server resources — such work is queued (Laravel database queue, processed by the cron-driven scheduler) or rate-limited per Section 11.3's general ceilings.
- **Pagination is mandatory** on every list endpoint (products, orders, customers, coupons, etc.) — no endpoint may return an unbounded result set, both for performance and to prevent a single request from being used to exhaust database/memory resources.

### 11.5 Transport & Header Security

- HTTPS is enforced end-to-end in production; HTTP requests are redirected, and HSTS is enabled.
- Security headers are set by a Laravel middleware (or the web server config) on every response: Content-Security-Policy, X-Content-Type-Options, X-Frame-Options (or frame-ancestors via CSP), Referrer-Policy, and HSTS.
- The storefront, back-office and application share one origin (`https://frabrilike.com`), so no cross-origin access is needed. CORS allows no other origin (Laravel `config/cors.php`); wildcard (`*`) CORS is never used on any authenticated endpoint.
- Session cookies are `httpOnly`, `secure`, and `sameSite=lax` (or `strict` for the back-office). Because auth is cookie-session based, every state-changing request carries Laravel's CSRF token (`@csrf` in forms, the `X-CSRF-TOKEN` header on Alpine.js `fetch` calls). Only provider webhooks are exempt from CSRF, and they are verified by signature/secret instead (Section 11.8).

### 11.6 Input Validation & Injection Prevention

- Every endpoint validates its input against explicit rules (a Laravel Form Request; only `$request->validated()` data is used) before touching business logic — reject unknown/malformed fields rather than passing them through.
- All database access goes through Eloquent / the query builder with bound parameters (raw SQL only with `?` bindings) — no raw string-concatenated SQL, consistent with the backend access pattern already fixed in Section 1.1.
- File uploads (product images, bKash screenshots) are validated by actual content/MIME type (not just file extension) and re-encoded or scanned before storage where feasible, and stored on the Laravel filesystem outside any executable path: sensitive files (bKash screenshots) on the private disk, served only through an authorized route; product images on the public disk, where PHP execution is disabled.
- Output that renders user-supplied content in Blade views (e.g. product reviews, customer-entered names) is escaped with `{{ }}` to prevent stored XSS; `{!! !!}` is used only for HTML sanitized on the server. Alpine.js binds user text with `x-text`, never `x-html`. Input validation and output escaping are both required — neither assumes the other has happened.

### 11.7 Authentication & Session Security

- Passwords are hashed with `bcrypt` or `argon2` (never reversible encryption or a fast general-purpose hash); a minimum password policy is enforced at registration and password-reset time.
- Sessions are server-side Laravel sessions (database driver) with a bounded lifetime. The session ID is regenerated on login and invalidated on logout or password change, so any session can be revoked. If "remember me" is used, the remember token is stored hashed and rotated.
- Every RBAC-protected route (Section 6) re-checks authorization server-side on each request — the frontend hiding a button or menu item is never treated as sufficient access control, consistent with the enforcement rule already stated in Sections 5.15, 7.9, and elsewhere.
- Admin/Manager accounts are held to the same or stricter password/lockout policy as customer accounts (Section 11.3) — back-office access is a higher-value target, not an exception.

### 11.8 Payment-Specific Security

- The backend never stores or transmits raw card numbers/CVV; payment methods are limited to bKash (manual verification per Section 3) and COD per the existing payment design, and any future card-based gateway integration must use the gateway's own hosted checkout/SDK so PCI scope stays off the platform's servers.
- Order/payment amounts are always recalculated and verified server-side before an order is marked paid or confirmed — the backend never trusts a client-submitted total, consistent with the coupon discount calculation already being server-authoritative (Section 10.x).
- Any payment or courier webhook endpoint verifies the provider's signature before acting on the payload, and is itself rate-limited per Section 11.3's general ceilings to prevent it being used as a DoS vector.

### 11.9 Dependency & Infrastructure Hygiene

- Dependencies are kept current via routine `composer audit` (PHP packages) and `npm audit` (build-time-only Vite/Tailwind packages), plus automated dependency update tooling (e.g. Dependabot); known-vulnerable packages are not shipped to production.
- Environment secrets (API keys, DB credentials, `APP_KEY`) live only in the server's `.env` file, outside the web root, consistent with the credential-handling rule already fixed in Sections 4.8, 5.5, 6.7, and 7.4 — never committed to source control.
- Centralized logging captures authentication failures, rate-limit rejections (11.2), and 4xx/5xx spikes, with alerting so an in-progress attack (credential stuffing, coupon brute-forcing, scraping) is noticed operationally, not just blocked silently.
- Database backups are taken on a regular schedule (a daily `mysqldump` from cron, with copies kept off the server) and restore is tested at least once before launch.

### 11.10 Non-Goals

This file defines the baseline hardening required for a production Bangladesh-focused clothing e-commerce platform at this scale. It does not mandate enterprise-scale infrastructure (dedicated SOC, custom WAF rules beyond the CDN's defaults, multi-region failover) unless a later requirement explicitly calls for it — no speculative infrastructure beyond what Section 1.1 already scopes.

**Diagram:**

```mermaid
flowchart TB
    subgraph Edge["Edge / Network"]
        CDN["CDN / WAF<br/>(volumetric DDoS, static asset caching)"]
    end

    subgraph App["Laravel application"]
        RL["Rate Limiter<br/>(per-account + per-IP, 429 + Retry-After)"]
        HD["Security-header middleware, CSRF,<br/>HTTPS/HSTS"]
        VAL["Form Request validation<br/>Eloquent / bound queries"]
        AUTH["Session auth +<br/>RBAC re-check per request (gates/policies)"]
    end

    subgraph Data["Same host"]
        DB[("MySQL 8")]
        Storage["Laravel filesystem<br/>(private + public disks)"]
    end

    Client["Storefront / Admin Client"] --> CDN --> RL --> HD --> VAL --> AUTH --> DB
    AUTH --> Storage

    RL -.->|"limit exceeded"| Reject["429 Too Many Requests"]
```
