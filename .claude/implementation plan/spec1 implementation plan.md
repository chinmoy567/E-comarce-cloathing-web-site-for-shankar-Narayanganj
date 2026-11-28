# Spec 01 — Repository Foundation, Laravel Bootstrap, and Shared Conventions

## Context

The original Express/Next.js foundation in `backend/`, `frontend/` and `shared/` is the reference implementation. This plan builds the Laravel 12 equivalent in `laravel/` so that every later slice plugs into **one** layering convention, **one** error shape, **one** validation mechanism (Form Requests), **one** pagination convention and **one** migration mechanism (Laravel migrations).

Outcome: a Laravel 12 (PHP 8.3) app that boots against MySQL, a health route, the full exception taxonomy, Form Request base class, security headers, request ID, Blade layouts with the exact design-system Tailwind tokens (built locally with Vite), and Pest against a MySQL test database. **No business feature** — business tables are spec 02, auth/RBAC is spec 03, rate limiting is spec 04.

Spec: `.claude/implementation specs/01-repo-foundation-and-api-conventions.md`. Conversion context: spec 23 §1–§2, §9, §10.

### Decisions carried forward

- **Single repository.** The Laravel app lives in `laravel/` beside the legacy folders until the cut-over (spec 23 O-2).
- **Test runner:** Pest on PHPUnit, project-wide, against a real MySQL test database (`frabrilike_test`), never SQLite.
- **Logging:** Monolog daily channel with a redaction processor for `password`, `token`, `authorization`, `secret`, `access_token` (replaces pino redaction).
- **Body limit:** 100 KB global default; upload routes override it in spec 06.

---

## Approach

### Step 1 — Project skeleton

- `composer create-project laravel/laravel laravel` (Laravel 12); require `pestphp/pest`, `pestphp/pest-plugin-laravel`, `brick/math`, `symfony/html-sanitizer` (used from spec 04), `intervention/image` (spec 06).
- `.env.example` with `APP_NAME=Frabrilike`, `APP_URL=https://frabrilike.com`, `APP_TIMEZONE=UTC`, `DB_CONNECTION=mysql`, `CACHE_STORE=database`, `SESSION_DRIVER=database`, `QUEUE_CONNECTION=database`. Never commit `.env`.
- `.gitignore` covers `.env*`, `.secrets/`, `vendor/`, `node_modules/`, `storage/*.key`.

### Step 2 — Backend conventions

- `config/site.php` (name, domain, url from `APP_URL`, email sender, whatsapp number) and `config/frabrilike.php` (operational parameters).
- `app/Exceptions/` — `AppException` plus `ValidationFailed`, `Unauthorized`, `Forbidden`, `NotFound`, `Conflict`, `InvalidTransition`, `RateLimited`, `Upstream`, `Internal`; rendering in `bootstrap/app.php` → `withExceptions()` (JSON envelope for `/api/*`, Blade error pages / redirect-back for web).
- `app/Http/Requests/BaseFormRequest.php` rejecting unknown fields.
- `app/Http/Middleware/` — `AssignRequestId`, `SecurityHeaders`, `LimitRequestBody`; middleware order as in the spec, with the limiter position reserved for spec 04.
- `app/Support/ApiResponse.php` (envelope + pagination block), `PageSize` rule.
- `GET /api/health` → `HealthController` → `HealthService` (`SELECT 1`).

### Step 3 — Migrations

Framework tables only: `cache`, `cache_locks`, `jobs`, `job_batches`, `failed_jobs`, `sessions` (database drivers — no Redis on the host). Laravel's default `users` migration is removed; spec 02 defines `users`.

### Step 4 — Frontend

- `tailwind.config.js` with the exact design tokens (colours, spacing, breakpoints, Inter) and `content` over `resources/views/**/*.blade.php` and `resources/js/**/*.js`.
- `resources/views/layouts/storefront.blade.php` and `layouts/admin.blade.php`; `<html lang="en">`, mobile-first gutters.
- `resources/js/app.js` (Alpine.js) and `resources/js/api.js` (fetch wrapper with CSRF header and error-envelope unwrapping).
- `/` placeholder page rendering the health result.
- `npm run build` locally; `public/build/` is the deployed artefact. No Node on the server.

### Step 5 — Scheduler and cron

`routes/console.php` exists (empty schedule); the single cron line is documented in spec 23 §10.

### Step 6 — Tests (`tests/shared/`)

The nine tests in the spec's "Tests required" list; `phpunit.xml` with a `shared` test suite and `DB_DATABASE=frabrilike_test`.

---

## Critical files created

`laravel/bootstrap/app.php`, `config/site.php`, `config/frabrilike.php`, `app/Exceptions/*`, `app/Http/Middleware/{AssignRequestId,SecurityHeaders,LimitRequestBody}.php`, `app/Http/Requests/BaseFormRequest.php`, `app/Support/ApiResponse.php`, `app/Http/Controllers/HealthController.php`, `resources/views/layouts/*.blade.php`, `tailwind.config.js`, `resources/js/{app,api}.js`, `tests/Pest.php`, `tests/shared/*`, `phpunit.xml`.

## Out of scope (deferred, per spec)

Business tables (02), auth/RBAC (03), rate limiting (04), storage disks for uploads (06), storefront/admin pages (07+), hosting setup (spec 23 §10).

## Verification

```bash
cd laravel
php artisan migrate            # framework tables; second run: "Nothing to migrate"
php artisan test --testsuite=shared
php artisan serve              # GET /api/health → {"data":{"status":"ok",...,"database":"ok"}}
npm run build                  # Vite output in public/build
```

Also check: a foreign `Origin` gets no CORS allow header; a 200 KB body to a non-upload route returns 413; an unknown field returns `VALIDATION_ERROR`; a thrown `RuntimeException('boom')` returns the generic message with `boom` only in the log.
