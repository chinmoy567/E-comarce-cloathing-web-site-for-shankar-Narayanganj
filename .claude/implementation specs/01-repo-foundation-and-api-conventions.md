# 01 — Repository Foundation, Laravel Bootstrap, and Shared Conventions

## Goal

After this slice the repository contains a working Laravel 12 (PHP 8.3) application in `laravel/` that boots, connects to MySQL, exposes a health endpoint, and enforces one shared request/response/error convention for both Blade pages and the small set of JSON endpoints. It renders a base Blade layout styled with the design system's Tailwind tokens (CSS/JS built locally with Vite, compiled assets committed to the deploy), with Alpine.js available for small interactive pieces. No business feature exists yet. This slice exists so that every later slice plugs into one layering convention, one error shape, one validation mechanism (Form Requests) and one migration mechanism (Laravel migrations) instead of inventing its own.

## Requirement references

- `01-overview.md` §1.1 — fixed stack (Laravel Blade + Tailwind + Alpine.js frontend; PHP 8.3 / Laravel 12 backend; MySQL 8 / MariaDB 10.6+; Laravel filesystem storage; one shared cPanel host, cron, no Node at runtime); all DB access goes through Laravel; the browser never talks to the database; authorization is enforced in Laravel.
- `01-overview.md` §1 — two interfaces: Customer Storefront and Admin/Manager Back-office.
- `11-security-hardening.md` §11.5 — HTTPS/HSTS, security headers, same-origin (no CORS), cookie flags, CSRF.
- `11-security-hardening.md` §11.6 — every endpoint validates input against explicit rules before business logic; parameterized DB access only.
- `11-security-hardening.md` §11.4 — request body size limits (100 KB for ordinary requests), pagination mandatory on all list endpoints.
- `11-security-hardening.md` §11.9 — secrets only in `.env`, never committed.
- `06-rbac.md` §5.19 — role values constrained to `ADMIN` / `MANAGER` / `CUSTOMER` (the column is created in spec 02; this spec only establishes the `App\Enums\UserRole` location).
- Skills: `backend` §1–2 (fixed stack, routes → controllers → Form Requests → services → Eloquent layering), `database` §0, §1, §5, §6 (access pattern, `snake_case`, migrations, pagination), `frontend` §1, §8 (stack, design tokens), `security` §0 (Laravel is the only authorization layer).
- Conversion context: spec **23** §1–§2 (hosting constraints and project layout).

## Depends on

None. This is the first slice.

## Scope

**In scope**

- Laravel 12 project in `laravel/` with `composer.json`, `package.json` (build-time only: Vite, Tailwind, Alpine.js), `phpunit.xml`, Pest.
- Backend: `bootstrap/app.php` middleware and exception configuration, `.env` loading, `config/site.php` (identity), `config/frabrilike.php` (operational parameters), MySQL connection, security-header middleware, request-body limit middleware, request-ID middleware, structured logging with redaction, centralized exception rendering, Form Request base class rejecting unknown fields, standard JSON success/error envelope for `/api/*`, pagination convention, `GET /api/health`.
- Layering skeleton: `app/Http/Controllers`, `app/Http/Requests`, `app/Http/Middleware`, `app/Services`, `app/Models`, `app/Enums`, `app/Exceptions`, `app/Support`.
- Laravel migrations directory (`database/migrations/`), the framework's own tables (`migrations`, `cache`, `cache_locks`, `sessions`, `jobs`, `job_batches`, `failed_jobs`) and no business table.
- Frontend: Blade layouts `layouts/storefront.blade.php` and `layouts/admin.blade.php`, Tailwind configured with the exact design-system tokens, Inter font, Alpine.js entry, a small `resources/js/api.js` fetch helper for JSON calls, and a `/` placeholder page.
- Scheduler entry point (`routes/console.php`) and the single cron line documented (spec 23 §10).
- `.env.example`; `.gitignore` covering `.env*`, `.secrets/`, `vendor/`, `node_modules/`, `storage/*.key`.
- Pest configured against a separate MySQL test database with one passing smoke test.

**Out of scope / deferred**

- Any business table — deferred to spec **02**.
- Any authentication or RBAC — deferred to spec **03**.
- Rate limiting — deferred to spec **04** (this slice only reserves the middleware position).
- Storage disks for uploads — deferred to spec **06**.
- Any storefront or admin page beyond a placeholder — deferred to specs **07** onward.
- CDN/WAF and hosting infrastructure (`11-security-hardening.md` §11.4 calls this a deployment concern; see spec 23 §10).

## Database changes

Migration files: Laravel's default `0001_01_01_000000_create_users_table.php` is **replaced** (the `users` table is defined in spec 02), keeping only:

- `0001_01_01_000001_create_cache_table.php` — `cache`, `cache_locks` (database cache store; used for rate limits and locks, since there is no Redis).
- `0001_01_01_000002_create_jobs_table.php` — `jobs`, `job_batches`, `failed_jobs` (database queue, drained by the cron-driven scheduler).
- `2026_12_01_000001_create_sessions_table.php` — `sessions` (database session driver).

Laravel creates and maintains the `migrations` bookkeeping table itself.

Conventions fixed here and binding on every later spec (per the `database` skill §1, §5):

- MySQL 8 / MariaDB 10.6+, InnoDB, `utf8mb4` / `utf8mb4_unicode_ci`.
- `snake_case` table and column names; plural table names.
- Every table has `id char(36)` (UUID, `$table->uuid('id')->primary()`, model `use HasUuids`), `created_at` and `updated_at` as `datetime(6)` in UTC (`$table->datetimes(6)`) unless the spec states otherwise.
- All money columns are `decimal(12,2)` in BDT, cast `decimal:2`. Never floating point. Arithmetic uses `brick/math` `BigDecimal`.
- Status/enum columns are `varchar(32)` with a `CHECK (col IN (...))` and a PHP backed enum cast.
- Migrations are timestamp-named Laravel migrations, forward-only once deployed, never edited after being applied to production.

## Backend work

### Directory layout

```text
laravel/
  app/
    Enums/          UserRole.php (values fixed in spec 02)
    Exceptions/     AppException.php + ValidationFailed, Unauthorized, Forbidden, NotFound,
                    Conflict, InvalidTransition, RateLimited, Upstream, Internal
    Http/
      Controllers/  HealthController.php
      Middleware/   AssignRequestId.php, SecurityHeaders.php, LimitRequestBody.php
      Requests/     BaseFormRequest.php (rejects unknown fields)
    Services/       HealthService.php
    Support/        ApiResponse.php, SiteUrl.php
  bootstrap/app.php (routing, middleware groups, exception rendering)
  config/site.php, config/frabrilike.php
  database/migrations/
  resources/views/layouts/, resources/css/app.css, resources/js/app.js, resources/js/api.js
  routes/web.php, routes/api.php, routes/console.php
  tests/Pest.php, tests/TestCase.php, tests/shared/
```

Layering rule (per the `backend` skill §2), binding on all later specs: **route → middleware → controller → Form Request → service → Eloquent model.** A route file never contains logic; a controller never builds queries or applies business rules; only services write to the database.

### Routes

| Method | Path | Auth | Permission |
| --- | --- | --- | --- |
| `GET` | `/api/health` | none | none |

```php
// GET /api/health -> 200
// { "data": { "status": "ok", "uptimeSeconds": int, "database": "ok" | "unavailable" } }
```

The handler performs one trivial `SELECT 1` through the DB connection to report `database`. It never returns version strings, env values, or connection details. `uptimeSeconds` is measured from the deployed release's boot timestamp stored in the cache. PHP has no long-running process, so this is "time since last deploy", which is documented in the response docs.

### Shared JSON envelope (`app/Support/ApiResponse.php`)

Every JSON endpoint in every later spec uses these shapes. No endpoint invents its own. Blade pages do not use the envelope; they receive view data and flashed errors.

```text
Success:      { "data": T }
List success: { "data": T[], "pagination": { "page", "pageSize", "total", "totalPages" } }
Error:        { "error": { "code": string, "message": string,
                           "details"?: [{ "field": string, "message": string }] },
                "requestId": string }
```

### Exception taxonomy (`app/Exceptions/`)

An `AppException` base class with subclasses mapping to fixed status codes. Later specs reference these by name rather than hand-writing status codes.

| Class | Status | `code` |
| --- | --- | --- |
| `ValidationFailed` (also Laravel's `ValidationException`) | 400 for `/api/*` (422 is remapped to keep the existing contract); redirect back with errors for Blade forms | `VALIDATION_ERROR` |
| `Unauthorized` (also `AuthenticationException`) | 401 / redirect to the right login page | `UNAUTHORIZED` |
| `Forbidden` (also `AuthorizationException`) | 403 | `FORBIDDEN` |
| `NotFound` (also `ModelNotFoundException`) | 404 | `NOT_FOUND` |
| `Conflict` | 409 | `CONFLICT` |
| `InvalidTransition` | 409 | `INVALID_TRANSITION` |
| `RateLimited` (also `ThrottleRequestsException`) | 429 + `Retry-After` | `RATE_LIMITED` |
| `Upstream` | 502 | `UPSTREAM_ERROR` |
| `Internal` | 500 | `INTERNAL_ERROR` |

`bootstrap/app.php` → `withExceptions()` is the only place that turns an exception into a response. It logs the full exception with the request ID. For `/api/*` it returns only `code`, `message` and field-level `details`. For web routes it renders `resources/views/errors/{status}.blade.php` or redirects back with a flashed message. Any unrecognized exception becomes `INTERNAL_ERROR` with the generic message `"An unexpected error occurred."`; the original message is never sent to the client (`security` skill: error hygiene). `APP_DEBUG=false` in production is a hard rule.

### Validation (`app/Http/Requests/BaseFormRequest.php`)

Every write endpoint has a Form Request extending `BaseFormRequest`. Its `rules()` define the accepted fields. A `prepareForValidation()`/`after()` hook rejects any input key not present in `rules()` (the equivalent of today's `.strict()` schemas), producing a `VALIDATION_ERROR` naming the unknown field (`11-security-hardening.md` §11.6). Controllers read only `$request->validated()`. Query-string filters use the same mechanism.

### Pagination

A shared `PageSize` rule (`page` ≥ 1 default 1, `pageSize` 1–100 default 20) and `ApiResponse::paginated($paginator)` building the `pagination` block. Blade list pages use `->paginate($pageSize)->withQueryString()`. Mandatory on every list (`11-security-hardening.md` §11.4).

### Database access

Laravel's `mysql` connection from `DB_HOST`, `DB_PORT`, `DB_DATABASE`, `DB_USERNAME`, `DB_PASSWORD`, with `charset=utf8mb4`, `collation=utf8mb4_unicode_ci`, `strict=true` and the session time zone forced to `+00:00`. The credentials exist only in `.env` on the server. They are never logged, never returned in a response, and never rendered into a view.

### Configuration

`.env` is read only by `config/*.php`. Application code reads `config('...')`, and `php artisan config:cache` is used in production. `AppServiceProvider::boot()` checks that the required keys are present (`APP_KEY`, `APP_URL`, `DB_*`) and throws a startup error naming the missing key but never printing any value.

Required in this slice: `APP_NAME=Frabrilike`, `APP_ENV`, `APP_KEY`, `APP_DEBUG`, `APP_URL` (`https://frabrilike.com` in production), `APP_TIMEZONE=UTC`, `LOG_CHANNEL`, `LOG_LEVEL`, `DB_*`, `CACHE_STORE=database`, `SESSION_DRIVER=database`, `QUEUE_CONNECTION=database`.

### Middleware order (`bootstrap/app.php`)

```text
global:   TrustProxies (only for the real proxy, spec 23 O-5)
          → AssignRequestId (sets X-Request-Id, Log::withContext)
          → SecurityHeaders
          → LimitRequestBody (100 KB default; upload routes override, spec 06)
web:      EncryptCookies → StartSession → ShareErrorsFromSession → VerifyCsrfToken
          → [rate limiters — reserved for spec 04] → routes
api:      [rate limiters — reserved for spec 04] → routes   (JSON only; session-aware
          JSON routes used by Alpine.js are registered in the web group under /api so
          they keep the session and CSRF)
```

No CORS: storefront, back-office and JSON endpoints share one origin (`config/cors.php` allows no other origin).

## Frontend work

- Blade layouts in `resources/views/layouts/`: `storefront.blade.php` (header, footer, `<x-seo>` slot, Meta Pixel slot reserved for spec 18) and `admin.blade.php` (back-office shell). `<html lang="en">`, mobile-first, 16px page gutters, English-only chrome.
- `tailwind.config.js` defines the design system's exact tokens (`design` skill, "Color Palette" / "Typography" / "Spacing System"). No colour outside this set may be used by any later spec:
  - `primary #DC143C`, `primary-hover #B01030`, `primary-active #A00E2A`, `secondary #1F2937`, `accent #059669`, `success #10B981`, `error #DC2626`, `warning #F59E0B`, `info #0EA5E9`, `background #FFFFFF`, `surface #F9FAFB`, `text-primary #111827`, `text-secondary #6B7280`, `text-tertiary #9CA3AF`, `border #E5E7EB`.
  - Spacing scale on a 4px base: `xs 4`, `sm 8`, `md 12`, `lg 16`, `xl 20`, `2xl 24`, `3xl 32`.
  - Breakpoints: `sm 375`, `md 768`, `lg 1024`, `xl 1280`, `2xl 1536`.
  - Font family Inter, self-hosted from `public/fonts` (or the Google Fonts stylesheet allowed by CSP).
  - `content` covers `resources/views/**/*.blade.php` and `resources/js/**/*.js`.
- `resources/js/app.js` starts Alpine.js. `resources/js/api.js` is a single `fetch` wrapper for JSON calls. It sends the `X-CSRF-TOKEN` header from `<meta name="csrf-token">`, unwraps `{ data }`, and throws an error object carrying `code`/`message`/`details`, so every Alpine component can render server validation errors rather than inventing its own (`frontend` skill §2, §10).
- `@vite(['resources/css/app.css', 'resources/js/app.js'])` in both layouts. `npm run build` runs on the developer machine. `public/build/` is deployed. The server never runs Node.
- A `/` placeholder page rendered by a controller that calls `HealthService`. It shows the result or a rendered error message, which proves the error/success discipline required of every later page.
- No database credential, API key or secret is ever passed to a view or into JavaScript.

## Security requirements

- `SecurityHeaders` sets CSP, `X-Content-Type-Options: nosniff`, `frame-ancestors 'none'` (via CSP) / `X-Frame-Options: DENY`, `Referrer-Policy`, and HSTS in production (§11.5). `.htaccess` redirects HTTP to HTTPS.
- Same-origin only; no CORS allowance for any other origin (§11.5).
- Body limit 100 KB globally through `LimitRequestBody`; upload routes get their own larger, separately-bounded limit in spec 06 (§11.4). PHP `post_max_size` is the outer bound.
- All secrets come from `.env`; `.env*` and `.secrets/` are gitignored; no credential literal appears in any tracked file (§11.9, `06-rbac.md` §5.12.1).
- The exception renderer never leaks stack traces, SQL text, driver error payloads, or env values. `APP_DEBUG=false` in production.
- CSRF protection is on for every web route from this slice onward.
- Rate limiting is *not* implemented here, but its middleware position is reserved so spec 04 does not have to restructure `bootstrap/app.php`.
- Authorization lives only in Laravel middleware, gates and policies (`01-overview.md` §1.1). Every later route performs its own server-side check.

## Data integrity / idempotency

No business data exists yet. Two conventions established here carry forward:

- `php artisan migrate` records each applied migration in `migrations` and never re-applies one, so running it repeatedly is safe.
- Money is `decimal(12,2)` everywhere, with `BigDecimal` arithmetic; no later spec may introduce a float money column or float arithmetic on money.

## Acceptance criteria

1. `php artisan migrate` against a fresh MySQL database creates the framework tables (`migrations`, `cache`, `cache_locks`, `sessions`, `jobs`, `job_batches`, `failed_jobs`); running it a second time reports "Nothing to migrate" and exits 0.
2. `php artisan serve` (locally) or the cPanel deployment serves `GET /api/health` with `200` and `{"data":{"status":"ok","uptimeSeconds":<n>,"database":"ok"}}`.
3. Booting with `APP_KEY` or `DB_DATABASE` unset fails with a message naming the key, and the message does not contain any other secret's value.
4. A cross-origin `fetch` to a JSON endpoint from another origin receives no `Access-Control-Allow-Origin` header; a same-origin call succeeds.
5. A `POST` with a body larger than 100 KB to a non-upload route returns `413`, not a parsed request.
6. A Form Request with `rules() = ['a' => 'required|string']` rejects `{"a":"x","b":1}` with `400` and `error.code === 'VALIDATION_ERROR'` naming field `b`.
7. Throwing `new RuntimeException('boom')` inside a controller returns `500` with `error.message === 'An unexpected error occurred.'`. The string `boom` appears in the log with the request ID and nowhere in the HTTP response body.
8. Every error response contains a `requestId` matching the `X-Request-Id` response header.
9. `/` renders at 375px width with no horizontal scroll and shows either the health result or a rendered error message.
10. `grep -ri "DB_PASSWORD\|APP_KEY" resources/` returns no match, and no view receives a config value from `database.*` or `services.*`.
11. Response headers on any response include `X-Content-Type-Options: nosniff` and a `Content-Security-Policy`.
12. `php artisan test` passes against the MySQL test database.

## Tests required

Per the `test` skill (infrastructure slice — standard coverage, no business rules yet). Folder `tests/shared/`:

1. **Health endpoint** — returns `200` and the documented shape.
2. **Config validation** — booting with a missing required key throws at startup.
3. **Form Request rejects unknown fields** — proves the strict-input convention (business rule: `11-security-hardening.md` §11.6, "reject unknown/malformed fields rather than passing them through").
4. **Exception hygiene** — an unexpected exception produces the generic message, and the original text does not appear in the response body (business rule: no internal detail leakage to clients).
5. **No cross-origin access** — no CORS allow headers are sent for a foreign `Origin` (business rule: §11.5, no wildcard CORS).
6. **Body size limit** — an oversized body is rejected with `413` (business rule: §11.4 DoS mitigation).
7. **Pagination convention** — out-of-range `pageSize` is rejected and defaults are applied (business rule: §11.4 mandatory pagination).
8. **Migrations are repeatable** — `migrate` twice applies each migration once; `migrate:fresh` on MySQL succeeds.
9. **CSRF on** — a web `POST` without a token returns 419.

## Open questions / assumptions

1. **Repository layout.** *Assumption:* the Laravel app lives in `laravel/` inside this repository, while the original `backend/`/`frontend/`/`shared/` folders remain as the reference until spec 23's cut-over (spec 23 O-2).
2. **Test runner.** Pest on PHPUnit, against a real MySQL test database (never SQLite, because CHECK constraints, generated columns and uniques are part of what is tested). This is the `test` skill's real requirement.
3. **Logger.** Laravel's Monolog `daily` channel in `storage/logs`, with a processor that redacts `password`, `token`, `authorization`, `secret` and `access_token` keys, satisfying §11.9's "never log secrets".
4. **Body limit.** §11.4 gives `100kb` as an example (`e.g.`). *Assumption:* adopt 100 KB literally as the global default; upload routes override it in spec 06.
5. **Session transport.** Cookie-based Laravel sessions (database driver) with CSRF, decided in spec **03**. JSON calls from Alpine.js are same-origin and carry the session cookie automatically.
6. **Uptime.** PHP has no persistent process, so `uptimeSeconds` reports time since the last deploy/cache warm. It is informational only.
