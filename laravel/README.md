# Frabrilike — Laravel application

The Frabrilike (https://frabrilike.com) storefront and Admin/Manager back-office:
Laravel 12 (PHP 8.3), Blade + Tailwind CSS + Alpine.js, MySQL 8. It runs on one shared
cPanel host with no Node, Redis or long-running process at runtime.

Requirements: `../.claude/project requirment documents/`. Build plan:
`../.claude/implementation specs/` (start with `23-laravel-mysql-conversion.md`).

## Local development (Windows)

The tools are installed in `%USERPROFILE%\devtools\` and on the user PATH:
PHP 8.3 (`php83\`), Composer (`composer\`), MySQL 8.4 (`mysql84\`). Node is used only
to build CSS/JS.

### Every time you start working

```bash
# 1. Start MySQL (it does not start automatically after a reboot)
%USERPROFILE%\devtools\start-mysql.bat

# 2. In laravel/: web server on http://127.0.0.1:8000 plus Vite hot reload
composer dev
```

Or run them separately: `php artisan serve` and `npm run dev`.
Stop MySQL with `%USERPROFILE%\devtools\stop-mysql.bat`.

### First-time setup (a fresh clone)

```bash
cd laravel
composer install
npm install
cp .env.example .env                 # then set DB_PASSWORD
cp .env.testing.example .env.testing # then set DB_PASSWORD
php artisan key:generate
php artisan key:generate --env=testing
php artisan migrate
npm run build
```

Local database credentials are in `%USERPROFILE%\devtools\mysql-credentials.txt`
(databases `frabrilike` and `frabrilike_test`, user `frabrilike`). Never commit any `.env` file.

### Tests

```bash
php artisan test                       # everything
php artisan test --testsuite=shared    # one spec folder
```

Tests run against the separate `frabrilike_test` MySQL database (never SQLite).
`tests/TestCase.php` refuses to run against a database whose name does not end in `_test`.
Folder layout: `tests/TEST_ORGANIZATION.md`.

### Windows notes

- Windows Smart App Control blocks some unsigned native files. Rollup's native module is
  blocked, so `package.json` overrides `rollup` with the official `@rollup/wasm-node`
  build (build-time only). If PHP prints "An Application Control policy has blocked this
  file", run the command again; the reputation check usually passes the second time.

## Conventions (spec 01)

- **Layering:** route → middleware → controller → Form Request → service → Eloquent model.
  Only services write to the database.
- **Validation:** every write has a Form Request extending `App\Http\Requests\BaseFormRequest`,
  which rejects unknown fields. Lists extend `ListRequest` (page ≥ 1, pageSize 1–100, default 20).
- **Errors:** services throw `App\Exceptions\*` (`Conflict`, `NotFound`, `InvalidTransition`, …).
  `App\Exceptions\ErrorResponder` is the only place they become responses:
  `{ "error": { code, message, details? }, "requestId" }` for `/api/*`, error pages or
  redirect-with-errors for Blade. Unexpected errors show "An unexpected error occurred."
- **JSON:** `App\Support\ApiResponse` (`ok`, `paginated`, `error`); in the browser,
  `resources/js/api.js`.
- **Identity:** `config('site.*')`, `site_url()`, `page_title()`. Never hard-code the brand or domain.
- **Config:** `env()` only inside `config/*.php`. Operational parameters live in `config/frabrilike.php`.
- **CSS:** design tokens in `tailwind.config.js` (colours, spacing `xs`–`3xl`, breakpoints).
  Use `max-w-page` / `max-w-content` / `max-w-narrow` for widths: `max-w-sm`/`xl`/`3xl`
  resolve to spacing tokens in Tailwind v4.
- **Alpine.js:** the CSP build (no `unsafe-eval`). Register components with
  `Alpine.data('name', ...)` in JS and use `x-data="name"` in Blade.
- **Inline scripts** must carry the CSP nonce: `nonce="{{ Vite::cspNonce() }}"`.
- **Specific error codes:** `Conflict::withCode('CUSTOMER_PHONE_EXISTS', '...')` keeps the
  class status (409) with a more specific `error.code`.

## Data conventions (spec 02)

- **Transactions:** every multi-statement atomic operation runs in one
  `DB::transaction(fn () => ..., attempts: 3)` on the single MySQL connection, with
  `lockForUpdate()` on the rows it must serialize on. Keep transactions short: never make an
  outbound HTTP call (courier, Meta, risk check, SMTP) inside one. Business logic stays in
  PHP services, never in stored procedures.
- **Uniques decide races:** "create or reuse" is one `INSERT ... ON DUPLICATE KEY UPDATE`
  (see `CustomerService::upsertByPhone`), never check-then-insert. Map
  `UniqueConstraintViolationException` (MySQL 1062) to a `Conflict` with a specific code.
- **Value sets:** `varchar(32)` + `CHECK (col COLLATE utf8mb4_bin IN (...))` + a PHP backed
  enum in `app/Enums` (UPPER_CASE cases). The `COLLATE utf8mb4_bin` matters: the column
  collation is case-insensitive. `tests/shared/EnumParityTest` fails if a CHECK and its enum
  drift apart; add a row there for every new value set.
- **Phones:** every phone goes through `App\Support\Phone::normalize()` before storage or lookup.
- **Writers:** `CustomerService`, `Staff\UserService`, `Auth\PermissionService` and
  `Audit\AuditLogger` are the only writers of their tables. The audit log is append-only.
- **Reference data:** seeders are idempotent upserts. The permission catalogue is also seeded
  by a migration, so `php artisan migrate` alone gives the 47 rows.
- **Concurrency tests:** `tests/Support/race.php` runs closures in separate PHP processes.
  Those test files must not use `RefreshDatabase` and must clean up their own rows.

## Schema conventions (Step 3, spec 23 §4)

- **Final schema, not history:** the migrations reproduce the final legacy schema (all of
  `backend/migrations`), one file per business area. `tests/spec-23-conversion/Fixtures/schema.json`
  is the expected column list; a deliberate schema change updates it in the same commit.
- **Partial uniques:** a legacy `UNIQUE ... WHERE col IS NOT NULL` is a plain unique (MySQL
  allows many NULLs). Any other `WHERE` becomes a generated column that is `NULL` when the
  predicate is false, plus a unique key. Use **STORED**, except when a base column has an
  `ON DELETE CASCADE` / `SET NULL` foreign key: MySQL refuses that, so use **VIRTUAL**
  (indexable in InnoDB). Generated columns are in the model's `$guarded` and are never imported.
- **Format CHECKs** that use `REGEXP` on letters also need `COLLATE utf8mb4_bin`, or `^[A-Z]`
  accepts lower case.
- **No CHECK on a column with an FK action** (CASCADE / SET NULL): MySQL refuses it. Enforce
  that rule in the service instead (`carts` owner rule, `CartService`).
- **Status writes:** `order_status`, `payment_status` and `shipment_status` change only inside
  `OrderStateMachine`, which sets `@frabrilike_transition_ctx = 1` in its transaction and clears
  it in `finally`. The `orders_status_write_guard` / `shipments_status_write_guard` triggers
  refuse any other change. Creating them needs `SUPER` or `log_bin_trust_function_creators=1`
  when binary logging is on (set in `devtools\my.ini`); if the host refuses, the migration logs
  a critical warning and continues (spec 23 H-3).
- **Reference rows:** couriers and shipping zones are seeded by their migrations (as the legacy
  ones were); geography only by `php artisan db:seed` (`GeographySeeder`, dataset in
  `database/data/geography/`). All seeders are idempotent and keep admin edits.

## Deployment (cPanel)

See `23-laravel-mysql-conversion.md` §10. In short: `npm run build` and
`composer install --no-dev` locally, upload the code and `public/build/`, then on the server
run `php artisan migrate --force` and `php artisan config:cache route:cache view:cache`.
One cron entry runs everything scheduled, including draining the database queue:

```
* * * * * cd ~/frabrilike/laravel && php artisan schedule:run >> /dev/null 2>&1
```
