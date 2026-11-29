---
name: security
description: Security implementation and review strategy for this Bangladesh e-commerce platform — what must be enforced where (Laravel middleware, gates and policies; never only in Blade or Alpine.js), rate limiting, input validation, secrets handling, and the highest-risk business-logic abuse paths defined in .claude/project requirment documents/
type: skill
version: 1.0
priority: high
---

# Security Skill

**For**: Bangladesh Fashion & Clothing E-Commerce Platform
**Purpose**: Define what "secure" means for this specific codebase, so security work (implementation via `security-agent`, review via `security-reviewer`) is checked against the same concrete list every time instead of generic OWASP advice.

This skill complements `security-agent` (implements fixes/hardening) and `security-reviewer` (audits and reports) — read it before either kind of work. It is not a replacement for reading `11-security-hardening.md` and the RBAC/state-machine docs in full; it's the index of what matters and why.

---

## 0. The facts that shape every review

Per `01-overview.md` Section 1.1: **one Laravel 12 application on one shared cPanel host is the only thing that talks to MySQL.** The browser never reaches the database, and authorization is enforced in Laravel only — `auth:admin` / `auth:customer` guards, `can:<permission>` middleware, gates and policies (Section 5.15).

This means:
- The real question is always: **does this Laravel route independently verify the caller's guard and permission before touching the database**, not "does the Blade view hide the button."
- `@can` in a view, a disabled button, or an Alpine.js check is never a control. A route without `can:` (or an `authorize()` call) behind a privileged action is a finding even if no UI links to it.
- Sessions are cookie-based, so **CSRF protection is load-bearing**: every state-changing web route must be in the `web` group with `VerifyCsrfToken`; the only exceptions are provider webhooks, which must verify the provider's signature/token instead.
- Secrets live in `.env` on the server. Any secret reaching a view, `@js()`, a `VITE_*` variable, the compiled `public/build/` assets, a log line, or a response is a **Critical** finding.
- Shared hosting: no Redis and every request may be a separate PHP process, so rate limits must use the database cache store; an `array` store silently disables them.

---

## Priority order (highest risk first)

1. **Authorization bypass on any Laravel route** — a protected action reachable without the matching permission check (Section 5.18 matrix). This is the most direct path to real financial/data harm.
2. **Order/payment/shipment state manipulation** — any way to write status directly instead of through the transition mechanism (`07-order-state-machine.md`), or to spoof a `Paid/Verified` payment.
3. **Price/coupon manipulation** — trusting a client-supplied discount or total instead of backend revalidation (`10-coupon-discount.md` Section 8.15–8.16).
4. **Secrets exposure** — courier credentials, DB credentials, `APP_KEY`, risk-provider key, Meta CAPI token, or any credential reaching views, compiled assets, logs, or responses.
5. **Injection and abuse-resistance** — SQL/XSS/SSRF/command injection, rate limiting gaps, brute-force resistance on auth/OTP.
6. Everything else in the Section 11 hardening checklist (headers, CORS, dependency hygiene) — real but lower urgency than the above.

---

## 1. Authentication & Session

- Passwords hashed with a modern algorithm (never plaintext/reversible/weak hash).
- OTP: bounded expiry, rate-limited attempts, not guessable/sequential, invalidated after use.
- Sessions: Laravel database sessions, `APP_KEY` held server-side only, httpOnly/secure/SameSite cookie, session ID regenerated on login, bounded lifetime, logout and password change actually delete the server-side session rows; customer and admin guards never accept each other's users.
- Login endpoint rate-limited per Section 11.3's matrix — credential stuffing and brute force must not be free.

## 2. Authorization / RBAC (`06-rbac.md`, Sections 5.10–5.19)

- Every protected Laravel route independently checks the caller's permission (`can:` middleware / gate) against the Section 5.18 matrix — never inferred from what the frontend shows or hides (Section 5.17).
- Role hierarchy is Admin/Manager only — no "Staff" or "Super Admin"; a lower role can never act on a higher one.
- Self-escalation is banned (5.15 rules 4 and 7) — a Manager cannot grant themselves a permission, and no actor can set a role above their own management scope, at creation or later change.
- A grantor cannot grant a permission they don't themselves hold (5.15 rule 6), enforced at grant time.
- The seeded system Admin account (5.12.3) cannot be deleted/disabled/role-changed via any path, including generic account-management endpoints.
- `courier.manage` and `courier.select` are separate checks (5.16) — verify independently, don't assume one implies the other.

## 3. Payment Security (bKash / COD)

- A customer can never set their own payment status to `Paid`/`Verified` — that transition requires `payment.verify` and is unreachable from customer-facing routes.
- Transaction ID / screenshot submission is not spoofable, and a valid Transaction ID cannot be replayed against a different order.
- The amount sent to payment/courier is always the server-computed final total (post-coupon), never a client-supplied value (Section 4.2, 8.16b).

## 4. Order/Payment/Shipment State Machine (`07-order-state-machine.md`)

- All status changes go through the one transition mechanism — a direct field write to order/payment/shipment status bypassing validation is both an architecture and a security violation (it's how a customer would fake a paid/confirmed order).
- Payment, order, and shipment status are independent fields (5.21.11) — a change to one must never leak into another.
- Courier/payment failures never cascade (Section 3.5, 4.11, 5.6): a failed courier call must never auto-reject a verified payment or auto-cancel a confirmed order — that would be both a bug and an availability-abuse vector.

## 5. Coupon / Price Integrity (`10-coupon-discount.md`)

- Preview-time discount values are never trusted at order placement — the backend must recompute and revalidate (8.15a/b) against the actual cart, eligibility, usage limits, and coupon status at submission time, not accept a client-supplied discount.
- Usage limits (global and per-customer) enforced with real concurrency safety, not a check-then-write race.

## 6. Input Validation & Injection (Section 11.6)

- Every write endpoint validates input through a Form Request (extending `BaseFormRequest`, which rejects unknown fields) before touching business logic; controllers use only `$request->validated()` — never `$request->all()` into `create()`/`update()`, and models declare `$fillable`.
- SQL injection: Eloquent/query-builder bindings only; raw SQL uses `?` bindings, never string concatenation (including `orderBy` column names, which must come from a whitelist).
- XSS: Blade `{{ }}` everywhere; `{!! !!}` only for content sanitized server-side before storage (product descriptions, CMS `CUSTOM_CONTENT`, Section 13); Alpine.js `x-text`, never `x-html`, for user data; JSON-LD printed with `JSON_HEX_TAG`.
- SSRF: any server-side fetch (courier webhooks, image/URL fetching) validates the target rather than fetching arbitrary caller-supplied URLs.
- File uploads (product images, bKash screenshots) validated by real content (`finfo`), type and size, re-encoded, stored under server-generated names; payment proofs on the private disk only, served through a permission-checked or signed route; PHP execution disabled on the public disk; uploaded SVG/HTML can't become stored XSS.

## 7. Secrets & Credentials

- Courier API credentials (Pathao/Steadfast), the risk-provider key and Meta CAPI access tokens: server-side `.env`/config (Meta pixel tokens encrypted in the database with `APP_KEY`) only, never returned in any API response (including Track Order, Section 4.16) or logged in plaintext (Section 4.8, 5.5, 8.6 Meta doc).
- DB credentials and `APP_KEY`: in `.env` outside the web root only, never in a `VITE_*` variable or any compiled asset; `APP_DEBUG=false` in production so error pages never print env values.
- `.env*` files git-ignored; no hardcoded secrets in source; `env()` called only inside `config/*.php`.

## 8. Public/Unauthenticated Endpoints

- Guest checkout, guest order lookup, and public Track Order (Section 2.9, 4.14, 4.16) are intentionally unauthenticated — don't "fix" this by adding a login gate — but they must return only the customer-safe, normalized model: no raw courier API responses, internal DB primary keys, admin notes, fraud/risk data, or full addresses beyond a delivery-area summary. An unresolved identifier and a resolved-but-foreign identifier must produce the same generic "not found" response (no enumeration oracle).

## 9. Rate Limiting & Abuse Resistance (Section 11.2–11.3)

- Login, OTP, password reset, payment-verification, search/checkout endpoints each rate-limited per the documented matrix (named `RateLimiter` limiters on the database cache store, keyed identifier + IP).
- Fraud/risk-check external API calls cached per customer (Section 7.6) — fresh checks only on an explicit action — and degrade gracefully on provider failure (7.8) without blocking order processing.

## 10. Headers, CORS, Cookies

- CSP, HSTS, X-Frame-Options (or equivalent clickjacking protection) set.
- Same origin only — no CORS allowance for other origins, never wildcard.
- Cookies: `HttpOnly`, `Secure`, `SameSite` set for the session and cart cookies; CSRF token on every web form and Alpine.js write.
- `TrustProxies` configured only for the real proxy (e.g. Cloudflare ranges), so `$request->ip()` cannot be spoofed via `X-Forwarded-For`.

---

## General rules for this project

- **Check the Laravel route first, always** — "which guard and which `can:` permission protect this route, and does the service re-assert the critical rule" is the question, not "does the view hide it."
- **A vulnerability with no plausible attack path from an unprivileged/unauthenticated client is not worth flagging as a finding** — but a theoretical gap in a payment/RBAC/state-machine path is worth flagging even without a fully worked exploit, because the blast radius is real money.
- **Cite `file:line` and the exact spec section violated** — a security finding tied to a documented rule (RBAC matrix, state-machine transition table, coupon revalidation rule) is not a style nit, it's a spec violation.
- **Never fix a security gap by weakening a control elsewhere** (loosening CORS, disabling validation) to unblock a legitimate flow — find the fix that keeps both intact.

## Commit and push after every change (mandatory, `CLAUDE.md` §12)

This rule has no exceptions. After **every single small change** you make (one fix, one
migration, one view, one test file, one doc edit), as soon as it is verified:

1. Run the relevant tests/checks. Never commit or push broken code.
2. Check `git status` and the staged diff. Stage **only the files you changed, by explicit
   path** (never `git add -A` / `git add .`), and never stage `.env*`, keys, tokens or
   credential files.
3. Commit one small, focused change with a clear message
   (e.g. `feat(cart): ...`, `fix(checkout): ...`, `test(spec12): ...`, `docs: ...`).
4. Push to the GitHub remote (`git push`) right after the commit.
5. Never batch unrelated changes, never leave finished work uncommitted or unpushed,
   never force-push, rewrite history, or skip hooks (`--no-verify`).
6. If a commit or push fails (hook, conflict, auth), stop and fix the cause or report it.
   Do not work around it silently.

A change is not "done" until it is committed **and** pushed. Report the commit hash in
your summary.
