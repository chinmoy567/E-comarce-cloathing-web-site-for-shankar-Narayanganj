# 23 — Conversion to PHP/Laravel + Blade + MySQL on Shared cPanel Hosting

## Goal

After this slice Frabrilike (https://frabrilike.com) runs as one Laravel 12 application on one
shared cPanel host: Blade pages (Tailwind CSS + Alpine.js) for the storefront and the
Admin/Manager back-office, Laravel as the business-logic authority, MySQL 8 as the database, and
the Laravel filesystem for images and payment screenshots. Every business rule that the
Express/Next.js/PostgreSQL system implements today behaves the same way after conversion, the
live data has been moved from Supabase to MySQL and verified, and the old system has been kept
read-only until that verification passed.

This spec is the conversion plan. It does not change any requirement. Specs 01–21 describe each
feature in Laravel terms. This spec says how to get from the current code to those specs, in
what order, and how to prove nothing was lost.

> **Numbering.** Spec 22 is taken by the existing `backend/tests/spec-22-storage` suite (storage
> tests written under spec 06's work). This spec is **23** to avoid that clash.

## Requirement references

- `01-overview.md` §1.0 (identity: Frabrilike, frabrilike.com) and §1.1 (fixed stack, now
  Laravel/Blade/MySQL, hosting constraints).
- `11-security-hardening.md` §11.2–11.9: rate limiting, request limits, headers, CSRF,
  validation, sessions, uploads, secrets, backups.
- `07-order-state-machine.md` §5.21 in full: every status rule must survive the conversion unchanged.
- `03-payment-order.md` §3 (idempotent order placement, bKash Transaction ID uniqueness),
  `10-coupon-discount.md` §8 (atomic usage counting), `04-courier-shipment.md` §4
  (courier isolation, idempotent sync), `08-analytics-meta.md` §6 (Pixel + CAPI dedupe),
  `09-fraud-risk-check.md` §7, `13-homepage-cms.md` §13.15 (SEO).
- Skills: `backend`, `database`, `frontend`, `security`, `seo`, `test`, `design` (all rewritten for Laravel).

## Depends on

All of specs 01–21 as currently implemented in `backend/`, `frontend/` and `shared/`. Those
folders are the reference implementation for this conversion and stay read-only until step 12
of the build order below.

---

## 1. Target architecture and hosting constraints

```text
Browser ──HTTPS──► (optional Cloudflare in front, §11.4)
                     │
             shared cPanel host
   ┌─────────────────┴──────────────────────────────────────────┐
   │ public_html (document root) → laravel/public/index.php       │
   │ Laravel 12 / PHP 8.3                                         │
   │   routes → middleware → controllers → Form Requests          │
   │          → services → Eloquent models                        │
   │   Blade views (+ Tailwind CSS, Alpine.js from public/build)  │
   │ MySQL 8 / MariaDB 10.6+ (InnoDB, utf8mb4)                    │
   │ storage/app/private  (payment proofs, report exports)        │
   │ storage/app/public   (product, category, CMS images)         │
   │ cron: * * * * * php artisan schedule:run                     │
   └──────────────────────────────────────────────────────────────┘
          │ outbound HTTPS (Laravel HTTP client, timeouts)
          ▼
   Pathao · Steadfast · BD Courier risk API · Meta Graph API · SMTP
```

Hosting facts this design assumes (verify each on the purchased plan before step 1, see §10):

| Constraint | Consequence in the design |
| --- | --- |
| PHP 8.3 with `pdo_mysql`, `mbstring`, `openssl`, `fileinfo`, `curl`, `gd` (with WebP), `intl`, `zip` | Required extensions. `bcmath` is optional because money uses `brick/math`. |
| No long-running processes, no supervisor | No `queue:work` daemon, no websocket server, no in-process timers. |
| No Redis | Cache, sessions, rate-limit counters, locks and queue all use the `database` driver. |
| Cron available | One entry runs `php artisan schedule:run` every minute. The scheduler runs the courier poll, report rollups, maintenance jobs, and `queue:work --stop-when-empty --max-time=50`. |
| No Node at runtime | Vite + Tailwind are built on the developer's machine. `public/build/` is uploaded. `npm` is a build-time tool only. |
| PHP `max_execution_time` (often 30–60 s) and memory limits | Every outbound call has an explicit timeout well under it. Heavy work (CSV exports, image re-encoding of large batches, Meta sends) goes to the queue, and each job is sized to finish inside one cron tick. |
| Shared IP / shared MySQL server | Use one MySQL user with privileges only on the Frabrilike database. Keep connections short (no persistent connections). |

Behaviour that changes **only in mechanism**, not in outcome:

- Queued work (Meta CAPI sends, report exports, non-OTP mail) can now wait up to about one
  minute before it runs, because the queue is drained by cron. No requirement sets a tighter
  deadline. OTP/password-reset email is sent synchronously (short SMTP timeout) so the §2.5
  expiry window is not eaten by queue delay.
- Sessions are server-side Laravel sessions instead of JWT access + refresh tokens. Existing
  logins do not carry over; every user signs in again after cut-over.

## 2. Laravel project layout and conventions

The application root is `laravel/` in this repository. Paths below are relative to it.

```text
laravel/
  app/
    Enums/                 OrderStatus, PaymentStatus, ShipmentStatus, PaymentMethod, UserRole,
                           AccountType, AreaUnitType, WardUnitType, PermissionTier, ProductStatus,
                           AttributeType, DiscountType, CouponStatus, CustomerEligibility,
                           ProductEligibility, SectionType, CmsStatus, RiskLevel, GeoLevel
    Exceptions/            AppException + ValidationFailed, Unauthorized, Forbidden, NotFound,
                           Conflict, InvalidTransition, RateLimited, Upstream (one HTTP status each)
    Http/
      Controllers/
        Storefront/        Home, Product, Category, Search, Cart, Checkout, OrderLookup,
                           TrackOrder, PaymentProof, Sitemap, Robots
        Account/           Auth (register/login/logout), PasswordRecovery, Profile, Addresses,
                           Orders, Wishlist, EmailVerification
        Admin/             Auth, Dashboard, Products, Categories, Attributes, Variants, Images,
                           Orders, Payments, Shipments, RiskCheck, Customers, Coupons,
                           HomepageSections, Campaigns, Managers, Permissions, AuditLogs,
                           Reports, Couriers, Shipping, MetaPixels
        Webhooks/          CourierWebhookController
        Api/               small JSON endpoints used by Alpine.js (cart, coupon preview,
                           shipping quote, geography, analytics event)
      Middleware/          AssignRequestId, SecurityHeaders, LimitRequestBody,
                           RequirePasswordChanged, EnsureActiveStaff
      Requests/            one Form Request per write endpoint (rules + authorize())
    Models/                one Eloquent model per table (HasUuids, $casts to enums/decimal/json)
    Policies/              OrderPolicy, ProductPolicy, ... ; plus Gate::before for Admin tier
    Services/              business logic (see §3); the only layer that writes
    Jobs/                  SendMetaEvent, GenerateReportExport, ...
    Console/Commands/      courier:poll, reports:refresh, reports:process-exports,
                           shipments:recover-stuck, admin:reset-password, db:backup,
                           legacy:import, legacy:verify
    Support/               Money (brick/math wrappers), Phone, SafeHttp (SSRF guard),
                           HtmlSanitizer, SiteUrl
  bootstrap/app.php        middleware groups, exception rendering, route files
  config/site.php          name, domain, url (from APP_URL), email sender, whatsapp_number
  config/frabrilike.php    business/operational parameters (rate limits, OTP TTL, report caps,
                           courier poll batch, stuck-parcel days) — all env-driven
  config/services.php      pathao, steadfast, bd_courier, meta (keys from .env)
  database/migrations/     Laravel migrations (§4)
  database/seeders/        PermissionSeeder, CourierSeeder, ShippingZoneSeeder,
                           GeographySeeder, SystemAdminSeeder
  resources/views/         layouts/, components/, storefront/, account/, admin/, emails/, errors/
  resources/css/app.css    Tailwind entry (design tokens in tailwind.config.js)
  resources/js/app.js      Alpine.js entry
  routes/web.php           storefront + account pages
  routes/admin.php         back-office pages (prefix /admin, guard admin)
  routes/api.php           JSON endpoints + webhooks (prefix /api)
  routes/console.php       Schedule:: definitions
  tests/                   Pest, spec-wise folders (§9)
```

Conventions (binding on specs 01–21):

- **Layering:** route → middleware → controller → Form Request → service → Eloquent model.
  Controllers hold no business logic and never build queries beyond loading what a service
  returns. Only services write to the database. Status columns are written only by
  `App\Services\Orders\OrderStateMachine` (spec 12).
- **Validation:** a Form Request for every write. Controllers use `$request->validated()` only.
  Unknown fields are rejected with a shared `RejectsUnknownFields` trait, which keeps the
  current `.strict()` behaviour.
- **Errors:** services throw `App\Exceptions\*`. `bootstrap/app.php` renders them as the same
  JSON envelope as today for `/api/*` (`{ error: { code, message, details? }, requestId }`) and as
  a flashed message or error page for Blade routes. Unexpected exceptions are logged with the
  request ID and shown as the generic "An unexpected error occurred.".
- **Money:** `decimal(12,2)` columns cast with Laravel's `decimal:2` cast. Arithmetic uses
  `brick/math` `BigDecimal` with half-up rounding in the one function each spec names (spec 10's
  rounding rule). No float arithmetic on money.
- **Time:** `APP_TIMEZONE=UTC`. Every datetime is stored in UTC. Asia/Dhaka is used only for
  display and for report day boundaries (spec 20).
- **IDs:** existing rows keep their UUIDs (`char(36)`, Laravel `HasUuids`). New rows get Laravel
  12's ordered UUIDs. Order numbers stay as they are.
- **Config:** `env()` is called only inside `config/*.php`. Code reads `config('...')`.
- **Pagination:** `->paginate()` with a page-size whitelist (1–100, default 20) on every list.

## 3. Module-by-module mapping

### 3.1 Backend (Express → Laravel)

| Current (`backend/src/…`) | Laravel |
| --- | --- |
| `app.ts`, `server.ts`, `routes/index.ts` | `bootstrap/app.php`, `routes/web.php`, `routes/admin.php`, `routes/api.php` |
| `config/env.ts`, `config/constants.ts`, `config/rateLimits.ts` | `.env` + `config/site.php`, `config/frabrilike.php`, `config/services.php`; limiter definitions in `AppServiceProvider::boot()` |
| `lib/supabase.ts`, `repositories/db.ts`, `lib/transaction.ts` (`withTransaction`) | Laravel DB connection; `DB::transaction()`; `lockForUpdate()` |
| `repositories/*.repository.ts` | Eloquent models + query scopes (repositories are not kept as a separate layer; complex read queries live in the service that owns them) |
| `repositories/pgErrors.ts` | `UniqueConstraintViolationException` handling (MySQL error 1062) in services |
| `lib/errors.ts`, `middleware/errorHandler.ts`, `middleware/notFound.ts` | `app/Exceptions/*` + `withExceptions()` in `bootstrap/app.php` |
| `middleware/validate.ts`, `validation/*.validation.ts` (zod) | `app/Http/Requests/*` Form Requests |
| `lib/pagination.ts` | `paginate()` + `PageSize` rule |
| `middleware/requestId.ts`, `lib/logger.ts` | `AssignRequestId` middleware + `Log::withContext(['request_id' => …])`; log redaction via a Monolog processor |
| `middleware/requireAuth.ts`, `optionalAuth.ts`, `lib/session.ts` (JWT + refresh + double-submit CSRF) | Session guards `customer` and `admin` (`config/auth.php`), `auth:admin` / `auth:customer` middleware, Laravel CSRF |
| `middleware/requirePermission.ts`, `services/permissions.service.ts` | Gates registered from the `permissions` table (`Gate::define` per key, resolved through `PermissionService::allows($user, $key)`), `can:` middleware, policies |
| `middleware/requirePasswordChanged.ts` | `RequirePasswordChanged` middleware |
| `middleware/rateLimit.ts`, `lib/rateLimiterStore.ts` (Redis) | `RateLimiter::for()` + `throttle:` middleware on the `database` cache store; custom login back-off in `LoginThrottle` |
| `middleware/httpsRedirect.ts`, `requestTimeout.ts`, `uploadLimit.ts` | `URL::forceHttps()` + `.htaccess` redirect; PHP `max_execution_time`; `LimitRequestBody` middleware + `post_max_size` |
| `middleware/rejectSectionTypeChange.ts` + DB trigger | `HomepageSection` model `updating` guard + Form Request rule (see §4.4) |
| `lib/password.ts` (bcrypt cost 12) | `Hash` facade, bcrypt driver, `BCRYPT_ROUNDS=12` |
| `lib/secretBox.ts` (AES-256-GCM `v1:` format) | Laravel `encrypted` cast (`APP_KEY`) on `meta_pixels.access_token_ciphertext`; legacy values re-encrypted during import (§5.4) |
| `lib/hash.ts`, `lib/phone.ts`, `lib/sanitizeHtml.ts`, `lib/urlValidation.ts`, `lib/safeFetch.ts` | `App\Support\…` (SHA-256 helpers, `Phone::normalize()`, `HtmlSanitizer` using `symfony/html-sanitizer`, URL rules, `SafeHttp` SSRF guard) |
| `lib/uploadValidation.ts`, `services/storage/imagePipeline.ts` (sharp) | `App\Services\Storage\ImagePipeline` with `intervention/image` (GD driver): sniff with `finfo`, re-encode to WebP, max edge 2000 px, strip metadata |
| `services/storage/*` (Supabase Storage, signed URLs) | `App\Services\Storage\*` on `Storage::disk('public')` / `Storage::disk('private')`; signed URLs become `URL::temporarySignedRoute()` routes behind a permission check |
| `services/adminAuth.service.ts`, `managers.service.ts`, `auditLog.service.ts` | `App\Services\Auth\AdminAuthService`, `App\Services\Staff\ManagerService`, `App\Services\Audit\AuditLogger` |
| `services/customer*.service.ts`, `oneTimeCode.service.ts` | `App\Services\Customers\*`, `App\Services\Auth\OneTimeCodeService` |
| `services/products.service.ts`, `categories.service.ts`, `slug.service.ts`, `publicProducts.service.ts`, `inventory.service.ts`, `productImages.service.ts` | `App\Services\Catalogue\*` (`InventoryService::decrementStock/restoreStock` keep their contract) |
| `services/cart/*`, `wishlist.service.ts` | `App\Services\Cart\CartService`, `CartPricingService::resolveCartForPricing()`, `WishlistService` |
| `services/coupon/*` | `App\Services\Coupons\CouponValidator`, `CouponCalculator`, `CouponService::recordCouponUsage()` |
| `services/checkout*.ts`, `checkoutPricing.ts` | `App\Services\Checkout\CheckoutPricing::priceCheckout()`, `OrderCreationService` |
| `services/orderStateMachine.ts`, `orderStatus.service.ts`, `paymentStatus.service.ts`, `shipmentStatus.service.ts` | `App\Services\Orders\OrderStateMachine` + transition tables in `App\Enums` |
| `services/adminOrderPanel.service.ts`, `adminDashboard.service.ts`, `adminCustomers.service.ts`, `customerOrderViews.service.ts`, `customerPaymentResubmission.service.ts` | `App\Services\Orders\*`, `App\Services\Customers\*` |
| `services/courier/*` (registry, adapters, mappings), `courierService.ts`, `courierConfig.service.ts`, `shipment*.service.ts`, `courierSync.service.ts` | `App\Services\Courier\CourierRegistry`, `Contracts\CourierAdapter`, `Adapters\PathaoAdapter`, `Adapters\SteadfastAdapter`, `ShipmentService`, `ShipmentSyncService` |
| `services/fraud/*` | `App\Services\Fraud\CustomerRiskService` + provider client |
| `services/analytics/*` (Meta CAPI, pixels, user data hashing, purchase event, server value) | `App\Services\Meta\*` + `App\Jobs\SendMetaEvent` |
| `services/homepageCms/*` | `App\Services\Cms\*` (content-config schemas become per-type validation rule sets) |
| `services/shipping/*` | `App\Services\Shipping\ShippingCalculator::computeShipping()`, `ShippingAdminService` |
| `services/reports*.ts`, `reportRollup.service.ts`, `reportExport.service.ts` | `App\Services\Reports\*`, `App\Jobs\GenerateReportExport` |
| `services/email/*` (SMTP sender, templates) | Laravel Mail (SMTP mailer) + Mailables + Blade email views |
| `services/geography.service.ts` | `App\Services\Geography\GeographyService` |
| `scripts/migrate.ts`, `mark-migrations.js` | `php artisan migrate` |
| `scripts/seedAdmin.ts`, `seedGeography.ts` | `SystemAdminSeeder`, `GeographySeeder` |
| `scripts/resetAdminPassword.ts` | `php artisan admin:reset-password` |
| `scripts/pollCourierStatus.ts`, `refreshReportRollups.ts`, `processReportExports.ts` | `courier:poll`, `reports:refresh`, `reports:process-exports`, all scheduled in `routes/console.php` |
| `scripts/backfillCustomerGeography.ts` | `php artisan geography:backfill-customers` (only if still needed after import) |
| `types/*.ts`, `shared/src` (enums, DTO types) | `app/Enums/*` backed enums; DTOs become arrays/`readonly` classes in services |

### 3.2 Frontend (Next.js → Blade)

Every Next.js page becomes a server-rendered Blade view on the **same URL**, so links, sitemap
entries and SEO equity carry over.

| Next.js route (`frontend/src/app`) | Laravel route → Blade view |
| --- | --- |
| `/` | `storefront.home` → `storefront/home.blade.php` |
| `/products`, `/category/[slug]`, `/search` | `storefront.products`, `storefront.category`, `storefront.search` |
| `/product/[slug]` | `storefront.product` (WhatsApp button component, spec 19) |
| `/cart`, `/checkout` | `storefront.cart`, `storefront.checkout` (Alpine.js for quantity, coupon and shipping quote, which call `/api/*`) |
| `/orders/lookup`, `/track-order` | `storefront.order-lookup`, `storefront.track-order` |
| `/auth/login`, `/auth/register`, `/auth/forgot-password` | `account.login`, `account.register`, `account.forgot-password` |
| `/account`, `/account/profile`, `/account/addresses`, `/account/change-password`, `/account/verify-email`, `/account/orders`, `/account/orders/[orderNumber]`, `/account/wishlist` | `account.*` views under `auth:customer` |
| `/admin/login`, `/admin/change-password` | `admin.login`, `admin.change-password` |
| `/admin` (shell) and every `/admin/(shell)/…` page (catalogue, content, customers, managers, marketing/coupons, orders, reports/*, settings/couriers, settings/meta-tracking, settings/shipping, audit-logs) | `admin.*` views extending `layouts/admin.blade.php` under `auth:admin` + `can:` |
| `robots.ts`, `sitemap.ts` | `Storefront\RobotsController`, `Storefront\SitemapController` |
| `components/*` (ProductCard, Header, Footer, forms, tables, modals) | Blade components in `resources/views/components` (`<x-product-card>`, `<x-header>`, `<x-form.input>`, `<x-admin.table>`, `<x-modal>` with Alpine.js) |
| `lib/site.ts` | `config/site.php` + `App\Support\SiteUrl` |
| `lib/apiClient.ts` | Not needed for pages. A ~30-line `resources/js/api.js` helper wraps `fetch` for the Alpine.js calls (adds `X-CSRF-TOKEN`, unwraps the error envelope). |
| Meta Pixel loader (`components/…`) | `<x-meta-pixel>` component in the storefront layout, fed by the enabled pixels list |
| `tailwind.config.ts`, `globals.css` | `tailwind.config.js`, `resources/css/app.css` (same tokens, see `design` skill) |

Rule: Blade is the default. Alpine.js is used only where a page needs interaction without a
full reload (variant picker, cart quantity, coupon apply, checkout address cascade, admin
modals, image upload preview). Server-side validation stays authoritative in every case.

## 4. PostgreSQL → MySQL schema mapping

Built from `backend/migrations/0001_baseline.sql` … `0028_meta_pixels.sql` and
`geography_and_courier_mapping.sql`. The Laravel migrations must reproduce the **final** schema
(after all 28 migrations), not replay the history. Use one migration per business area, in
dependency order, with file names `2026_12_01_000100_create_identity_tables.php`, and so on.

### 4.1 Type mapping

| PostgreSQL | MySQL 8 / Laravel | Notes |
| --- | --- | --- |
| `uuid DEFAULT gen_random_uuid()` | `char(36)` — `$table->uuid('id')->primary()`; model `use HasUuids` | Existing UUIDs are imported as they are. `pgcrypto` is no longer needed. |
| `uuid` FK | `$table->foreignUuid('x')->constrained(...)` | Same `ON DELETE` actions as today |
| `text` (short, indexed or unique) | `varchar(n)`. Use 255 by default, 64 for codes/hashes, 20 for phone, 100 for order number | InnoDB index-length limit |
| `text` (long free text) | `text` | descriptions, notes, reasons, error messages |
| `jsonb` | `json` | MariaDB stores it as `longtext` with a `JSON_VALID` check, so behaviour is the same. Never index into JSON. |
| `numeric(12,2)` / `(14,2)` / `(6,2)` | `decimal(12,2)` / `decimal(14,2)` / `decimal(6,2)` | cast `decimal:2` |
| `integer` | `int` (`integer()`); counters `unsignedInteger()` where a CHECK forces ≥ 0 | |
| `boolean` | `tinyint(1)` (`boolean()`) | import maps `t`/`f` → 1/0 |
| `timestamptz` | `datetime(6)` holding UTC (`dateTime('x', 6)`, `$table->datetimes(6)` for created/updated) | `datetime` rather than `timestamp`: MySQL `timestamp` stops at 2038-01-19 and converts with the session time zone. Coupon/campaign end dates can be years ahead. **Open decision O-1.** |
| `date` | `date` | |
| `CREATE TYPE … AS ENUM` | `varchar(32)` + PHP backed enum cast + `CHECK (col IN (...))` | Adding a value later is a migration that changes the CHECK and the PHP enum. No native `ENUM`, so the CHECK list can change without rebuilding the table. |
| `CHECK (...)` | `CHECK (...)` (enforced by MySQL ≥ 8.0.16 and MariaDB ≥ 10.2) **and** the same rule in the Form Request/service | See §4.3 for the CHECKs MySQL cannot express |
| `~ 'regex'` in CHECK | `REGEXP_LIKE(col, '...')` (MySQL) / `col REGEXP '...'` (MariaDB) | Write the CHECK as `col REGEXP '...'`, which both accept. |
| `upper(btrim(x))`, `lower(btrim(x))` in indexes | stored generated column + unique index (§4.2) | MariaDB has no functional indexes |
| `gin (name gin_trgm_ops)` trigram index | no equivalent; product search uses `LIKE '%term%'` on a `utf8mb4_unicode_ci` (case-insensitive) column | Same substring behaviour as today's `ILIKE`. Optional `FULLTEXT` later if the catalogue grows. **Open decision O-4.** |
| `DEFAULT now()` / `clock_timestamp()` | `DEFAULT CURRENT_TIMESTAMP(6)` / set by Eloquent | `order_status_history.created_at` uses `CURRENT_TIMESTAMP(6)` plus ordered UUIDs for stable ordering inside one transaction |
| `CREATE VIEW security_events` | Eloquent scope `AuditLog::securityEvents()` | No view needed |
| `plpgsql` functions and triggers | generated column or application guard (§4.4) | |
| `schema_migrations` | Laravel's `migrations` table | |
| `NOT VALID` constraints | not supported. The constraint is added after the import passes the check query, or enforced only in the service (§4.3). | |

### 4.2 Partial unique indexes

MySQL treats every `NULL` as distinct in a unique index, so `WHERE col IS NOT NULL` uniques
become plain unique indexes. Uniques with any other `WHERE` need a stored generated column that
is `NULL` when the predicate is false:

| Table | PostgreSQL | MySQL |
| --- | --- | --- |
| `users` | `UNIQUE (user_identifier)`, `(phone_number)`, `(customer_id)` `WHERE … IS NOT NULL` | plain `UNIQUE` on each |
| `users` | `UNIQUE ((true)) WHERE is_system_admin` | `system_admin_flag tinyint GENERATED ALWAYS AS (IF(is_system_admin, 1, NULL)) STORED` + `UNIQUE (system_admin_flag)` |
| `products`, `product_variants` | `UNIQUE (sku) WHERE sku IS NOT NULL` | plain `UNIQUE (sku)` |
| `product_images` | `UNIQUE (product_id) WHERE is_primary` | `primary_product_id char(36) AS (IF(is_primary, product_id, NULL)) STORED` + `UNIQUE` |
| `coupons` | `UNIQUE (upper(btrim(code)))` | `code_normalized varchar(64) AS (UPPER(TRIM(code))) STORED` + `UNIQUE` |
| `orders` | `UNIQUE (bkash_transaction_id)`, `UNIQUE (idempotency_key)` `WHERE … IS NOT NULL` | plain `UNIQUE` on each |
| `meta_event_log` | `UNIQUE (order_id, COALESCE(pixel_id,'')) WHERE event_name = 'Purchase' AND order_id IS NOT NULL` | `purchase_once_key varchar(120) AS (IF(event_name = 'Purchase' AND order_id IS NOT NULL, CONCAT(order_id, ':', COALESCE(pixel_id, '')), NULL)) STORED` + `UNIQUE` |
| `shipment_sync_events` | `UNIQUE (shipment_id, dedupe_key) WHERE applied` | `applied_dedupe_key varchar(255) AS (IF(applied, CONCAT(shipment_id, ':', dedupe_key), NULL)) STORED` + `UNIQUE` (a `NULL` `shipment_id` yields `NULL`, which matches PostgreSQL) |
| `shipments` | `UNIQUE (courier, courier_order_id) WHERE courier_order_id IS NOT NULL` | plain composite `UNIQUE (courier, courier_order_id)` |
| `shipping_zones` | `UNIQUE ((is_default)) WHERE is_default` | `default_flag tinyint AS (IF(is_default, 1, NULL)) STORED` + `UNIQUE` |
| `shipping_zone_districts` | `UNIQUE (lower(btrim(district)), metro_only)` | `district_key varchar(120) AS (LOWER(TRIM(district))) STORED` + `UNIQUE (district_key, metro_only)` |
| `carts` | `UNIQUE (token_hash) WHERE token_hash IS NOT NULL` | plain `UNIQUE` |
| `carts` | `UNIQUE (customer_id) WHERE customer_id IS NOT NULL AND status = 'ACTIVE'` | `active_customer_id char(36) AS (IF(status = 'ACTIVE', customer_id, NULL)) STORED` + `UNIQUE` |
| `one_time_codes` | `UNIQUE (purpose, user_id) WHERE consumed_at IS NULL AND invalidated_at IS NULL` | `live_key varchar(80) AS (IF(consumed_at IS NULL AND invalidated_at IS NULL, CONCAT(purpose, ':', user_id), NULL)) STORED` + `UNIQUE` |

Non-unique partial indexes (`report_exports … WHERE status = 'PENDING'`,
`meta_pixels … WHERE is_enabled`, `shipments … WHERE shipment_status = 'CREATING'`, and so on)
become ordinary composite indexes with the predicate column first, e.g. `(status, created_at)`.
`DESC` index directions are kept (MySQL 8 supports descending indexes; MariaDB ignores them,
which is harmless).

Every generated column is hidden from mass assignment (`$guarded`) and from imports, because
MySQL computes it.

### 4.3 CHECK constraints that need care

- **CHECK on a column used by an FK with a referential action is rejected by MySQL.** The
  affected rule is `carts_owner_check (customer_id IS NOT NULL OR token_hash IS NOT NULL)` with
  `customer_id … ON DELETE CASCADE`. Keep the cascade, drop the CHECK, and enforce the rule in
  `CartService` plus a test. Check every other CHECK against this rule while writing the
  migrations (`users_role_shape` uses `customer_id` with `RESTRICT`, which is allowed).
- **`orders_total_composition_check`** (`total_amount = subtotal - COALESCE(discount_amount,0)
  + shipping_amount`) is `NOT VALID` today because some historical rows may fail it. The import
  runs the check as a query first. If every row passes, add the CHECK. If any row fails, list
  those orders for the owner, leave the CHECK out, and rely on `OrderCreationService` (which
  already computes the total that way) and a Pest test.
- **`shipments_courier_fkey … NOT VALID`**: after import, verify every non-null
  `shipments.courier` exists in `couriers.code`, then add the FK normally.
- **`meta_pixels_ciphertext_format CHECK (… LIKE 'v1:%')`** is dropped, because Laravel's
  `encrypted` cast writes a different (base64 JSON) format.
- CHECKs that use `char_length(btrim(…))` become `CHAR_LENGTH(TRIM(…))`.

### 4.4 Triggers and functions

| PostgreSQL object | MySQL replacement |
| --- | --- |
| `shipment_status_ordinal()` + `shipments_status_sequence_trg` | `status_sequence` becomes a **stored generated column**: `CASE shipment_status WHEN 'NOT_CREATED' THEN 0 WHEN 'CREATING' THEN 1 WHEN 'CREATION_FAILED' THEN 1 WHEN 'CREATED' THEN 2 WHEN 'SHIPPED' THEN 3 WHEN 'IN_TRANSIT' THEN 4 WHEN 'OUT_FOR_DELIVERY' THEN 5 WHEN 'DELIVERY_FAILED' THEN 5 WHEN 'DELIVERED' THEN 6 WHEN 'RETURNED' THEN 6 END`. Same values, no trigger. The same ordinal is mirrored in `ShipmentStatus::ordinal()` for PHP-side comparisons. |
| `reject_section_type_change()` trigger | `HomepageSection::updating()` throws if `section_type` is dirty, and `UpdateHomepageSectionRequest` prohibits the field. A Pest test proves both. |
| Spec 12's `assert_status_write_allowed()` trigger (blocks status writes outside the transition service) | **Preferred:** a MySQL `BEFORE UPDATE` trigger on `orders` and `shipments` that raises `SIGNAL SQLSTATE '45000'` unless the session variable `@frabrilike_transition_ctx = 1`, which `OrderStateMachine` sets and clears inside its transaction (a MySQL user variable is session-scoped, so the service must reset it in a `finally`). **Fallback if the host does not allow `CREATE TRIGGER`:** status attributes are excluded from `$fillable` and guarded by a model `updating` hook that only accepts writes made through `OrderStateMachine`, plus an architecture test that fails if any other class writes a status column. See conflict H-3. |

## 5. Data migration from Supabase to MySQL

### 5.1 Principles

- Supabase stays the system of record until verification passes. Nothing in Supabase is changed
  or deleted by this process.
- The import is a repeatable Artisan command (`legacy:import`). It can be run against a fresh
  MySQL database as many times as needed (rehearsals) before the real cut-over.
- No business transformation during import. Rows are copied as they are, except for the
  mechanical conversions in §5.3.

### 5.2 Export (run on the developer's machine, never on the shared host)

1. Rehearsal: export from Supabase while the old site is live.
   Cut-over: put the old site into maintenance mode first, so no order is placed mid-export.
2. For each table, export with `psql` and an explicit column list, in FK order:
   `\copy (SELECT id, …, to_char(created_at AT TIME ZONE 'UTC', 'YYYY-MM-DD HH24:MI:SS.US') AS created_at, … FROM orders ORDER BY id) TO 'export/orders.csv' WITH (FORMAT csv, HEADER, NULL '\N')`.
   Booleans are exported as `1`/`0`, `jsonb` as text, and timestamps as UTC strings.
3. Export order: `geo_divisions`, `geo_districts`, `geo_upazilas`, `customers`, `users`,
   `permissions`, `user_permissions`, `categories`, `products`, `product_attributes`,
   `product_attribute_values`, `product_variants`, `product_variant_values`, `storage_objects`,
   `product_images`, `couriers`, `courier_location_mappings`, `shipping_zones`,
   `shipping_zone_districts`, `shipping_rates`, `shipping_unmatched_districts`, `coupons`,
   `coupon_products`, `coupon_categories`, `campaigns`, `homepage_sections`,
   `homepage_section_products`, `homepage_section_categories`, `campaign_products`,
   `campaign_categories`, `orders`, `order_items`, `coupon_usages`, `order_status_history`,
   `shipments`, `courier_requests`, `shipment_sync_events`, `courier_webhook_deliveries`,
   `customer_risk_checks`, `meta_pixels`, `meta_event_log`, `carts`, `cart_items`,
   `wishlist_items`, `email_verification_tokens`, `one_time_codes`, `audit_logs`,
   `report_daily_sales`, `report_exports`.
4. **Not exported:** `refresh_tokens` (replaced by Laravel sessions; everyone signs in again),
   `schema_migrations`, Redis rate-limit counters. Expired `one_time_codes` and
   `email_verification_tokens` may be skipped. **Open decision O-6.**
5. Download Storage objects: every object in the public product/CMS bucket and the private
   payment-proof bucket (Supabase CLI or Storage API with the service-role key, on the
   developer machine). Keep the same object paths. Record each file's SHA-256 for verification.
6. Write a manifest (`export/manifest.json`) with each table's row count and, for money tables,
   the sums of `orders.subtotal`, `orders.discount_amount`, `orders.shipping_amount`,
   `orders.total_amount`, `order_items.line_total` and `coupon_usages.discount_amount`.

### 5.3 Import (`php artisan legacy:import {path}`)

- Runs against a freshly migrated MySQL database (`php artisan migrate --seed` with seeders that
  insert the permission catalogue and couriers, which are then overwritten by the exported rows
  using upsert on their natural keys).
- Inserts in the export order above, in batches of 500, each table in a transaction.
  Self-references and staff references (`categories.parent_id`, `users.created_by`,
  `user_permissions.granted_by`) are inserted with the column `NULL`, then updated in a second pass, so FK
  checks stay **on** during the whole import.
- Mechanical conversions:
  - `users.password_hash`: bcrypt hashes from Node's `bcrypt` start with `$2b$`. PHP verifies
    them, but Laravel's bcrypt driver (with `hashing.bcrypt.verify` on) expects `$2y$`. Rewrite
    the prefix `$2b$` → `$2y$` (same algorithm, same hash). Users keep their passwords.
  - `meta_pixels.access_token_ciphertext`: decrypt the legacy `v1:<iv>:<tag>:<ciphertext>`
    AES-256-GCM value with the old `META_TOKEN_ENCRYPTION_KEY` (passed to the command through an
    environment variable, never stored in the repo), and save it through the model so the
    `encrypted` cast re-encrypts it with `APP_KEY`.
  - `storage_objects.bucket` → the Laravel disk name (`public` / `private`). Paths are kept.
  - Timestamps are already UTC strings. JSON columns are validated with `json_decode` before
    insert, and an invalid row aborts the import.
- Generated columns (§4.2, `status_sequence`) are never written. MySQL computes them, and the
  import proves the uniques still hold.
- Files from §5.2 step 5 are copied into `storage/app/public/...` and
  `storage/app/private/...` at the same relative paths.

### 5.4 Verification (`php artisan legacy:verify {path}`). All must pass before cut-over.

1. **Row counts:** every table's MySQL count equals the manifest count.
2. **Money totals:** the sums in the manifest match to the paisa.
3. **Spot checks:** for every table, 25 random primary keys (plus every row of `permissions`,
   `couriers`, `shipping_zones`, `shipping_rates`, `meta_pixels`) are compared column by column
   against the CSV source, after normalising booleans, decimals and timestamps.
4. **Integrity queries:** no orphan FKs (`LEFT JOIN … WHERE parent IS NULL`), every
   `coupons.usage_count` equals `COUNT(coupon_usages)` for that coupon (or the difference is
   explained and approved), no order has more than one shipment row (older orders may have none: the app treats a missing row as NOT_CREATED), no order violates
   `orders_total_composition_check` (§4.3), and every `shipments.status_sequence` matches its
   status.
5. **Files:** every `storage_objects` row has a file on the right disk with the recorded
   SHA-256 and byte size; every `product_images.storage_path` resolves.
6. **Functional smoke test** on the staging copy of the new site, with the accounts in
   `userid_password.md` (never printed): Admin login, Manager login (permissions match the old
   grants), customer login with an existing password, guest order lookup for a known order,
   Track Order for a shipped order, product pages render the imported images, one test order
   placed end to end (bKash and COD), and the Meta test event code receives
   PageView/Purchase with matching `event_id`.

### 5.5 Cut-over and rollback

1. Rehearse §5.2–5.4 at least once on staging, then fix and repeat until it is clean.
2. Cut-over window: old site to maintenance mode → final export → import → verify → switch
   DNS / document root to the Laravel app → watch logs.
3. **Rollback:** if any verification step fails, or a blocking defect appears after the
   switch, point DNS back to the old deployment and take it out of maintenance mode. Supabase
   has not been written to, so it is still complete up to the freeze. Orders placed on the new
   site between switch and rollback are re-entered by hand from the MySQL `orders` table, so
   keep that window short.
4. Supabase and the old deployment stay available, read-only, until the owner signs off on the
   new site after real orders have run through it. Only then are the Supabase project and the
   `backend/`, `frontend/` and `shared/` folders retired (step 12 of the build order).

## 6. Auth, sessions, rate limiting, uploads, CSRF

- **Guards:** `config/auth.php` defines two session guards on the `users` table:
  `customer` (role `CUSTOMER`, login by phone number) and `admin` (roles `ADMIN`/`MANAGER`,
  login by `user_identifier`). Each guard's user provider adds the role condition, so a customer
  session can never authenticate an `/admin` route and vice versa (§2.4, §5.15). Inactive staff
  (`is_active = false`) are rejected at login and on every request (`EnsureActiveStaff`).
- **Sessions:** `SESSION_DRIVER=database`, `SESSION_SECURE_COOKIE=true`, `http_only`,
  `same_site=lax`, a bounded lifetime from config. The session ID is regenerated on login and
  privilege change. All sessions of a user are invalidated on password change, Manager
  deactivation, and `admin:reset-password` (store `user_id` on the session row and delete by it).
- **`must_change_password`:** `RequirePasswordChanged` middleware sends the user to the change
  page until it is cleared (spec 03).
- **Passwords:** bcrypt, 12 rounds, the same minimum policy as today (Form Request rule object).
- **OTP / one-time codes:** `OneTimeCodeService` keeps today's rules exactly (hashed code,
  TTL, max attempts, one live code per user via the `live_key` unique).
- **Rate limiting:** every limiter from spec 04 becomes a named `RateLimiter::for()` with the same
  key (identifier + IP), the same env-driven thresholds (`RL_*` names kept), and a 429 response
  with `Retry-After` and the same generic body. Login exponential back-off is implemented in
  `LoginThrottle` on top of `RateLimiter::hit()/availableIn()`. Rejections are written to
  `audit_logs` (`rate_limit_rejected`). Store: `CACHE_STORE=database`.
- **Client IP:** configure `TrustProxies` only for the proxy actually in front (Cloudflare IP
  ranges if Cloudflare is used). Otherwise use the socket address. This replaces `TRUST_PROXY_HOPS`.
- **CSRF:** Laravel's `VerifyCsrfToken` on every web route. Alpine.js `fetch` sends
  `X-CSRF-TOKEN` from `<meta name="csrf-token">`. Only `/api/webhooks/*` is excluded, and those
  routes verify the provider's token or signature instead (§11.8). The old double-submit cookie
  is removed.
- **Uploads:** `ImagePipeline` accepts JPEG/PNG/WebP up to 5 MB (product, homepage and payment
  proof, the current limits). It sniffs the real type with `finfo`, decodes with GD (rejecting
  undecodable files), re-encodes to WebP at quality 82 with max edge 2000 px (which drops EXIF
  metadata), stores the file under a random name, and writes a `storage_objects` row with
  checksum and size. Payment proofs go to the `private` disk and are served only by
  `PaymentProofController@show` after `can:payment.view` (or by a short-lived signed route for
  the customer's own upload). The public disk has PHP execution disabled
  (`storage/app/public/.htaccess`: `php_flag engine off` / `RemoveHandler .php`).
- **Security headers:** `SecurityHeaders` middleware sets CSP (allowing the Meta Pixel origin
  only), `X-Content-Type-Options`, `frame-ancestors 'none'`, `Referrer-Policy`, and HSTS in
  production. `.htaccess` forces HTTPS.

## 7. External integrations

Each integration keeps its current behaviour, error handling and audit trail. Only the language
changes.

| Integration | Laravel home | Behaviour that must not change |
| --- | --- | --- |
| Pathao | `App\Services\Courier\Adapters\PathaoAdapter` | OAuth token issue/refresh with single-flight (a `Cache::lock('pathao-token')` replaces the in-process promise); token cached in the database cache; store ID from config; `supports_cancel = false`; status normalisation table identical; every call logged to `courier_requests` with a request digest and duration. |
| Steadfast | `App\Services\Courier\Adapters\SteadfastAdapter` | API key/secret headers; the "401 = not found" quirk handling; reference lookup; webhook token check on `POST /api/webhooks/courier/STEADFAST`. |
| Courier sync | `ShipmentSyncService`, `courier:poll` (scheduled every 15 minutes, env-configurable), `CourierWebhookController` | Idempotent ingestion through `shipment_sync_events` (`applied_dedupe_key` unique); stale/duplicate/invalid transitions skipped with the same skip reasons; `CREATING` lock and stuck-`CREATING` recovery (`shipments:recover-stuck`); never writes a status except through `OrderStateMachine`. |
| BD Courier risk check | `App\Services\Fraud\CustomerRiskService` + `BdCourierClient` | Explicit trigger only; cache by customer; band mapping (including `high_risk`); graceful `CHECK_FAILED`; only displayable fields returned. |
| Meta Pixel | `<x-meta-pixel>` Blade component | Loads every enabled pixel; the browser event uses the same `event_id` the server generates (`purchase:<order_number>` for Purchase); identical content fields in browser and server Purchase. |
| Meta CAPI | `App\Services\Meta\MetaCapiClient`, `App\Jobs\SendMetaEvent` | Purchase is claimed first in `meta_event_log` (`purchase_once_key` unique) inside the `CONFIRMED` transition and sent after commit through the queue. The value is the server-computed discounted total, identifiers are SHA-256 hashed, the test event code applies per pixel, and a failure is logged and never rolls back the order. |
| SMTP | Laravel Mail (`MAIL_MAILER=smtp`) | Same sender (`config('site.email_from_*')`), same templates (now Blade). OTP mail sent synchronously with a short timeout; other mail queued. |
| Outbound safety | `App\Support\SafeHttp` | Every call uses `Http::timeout()->connectTimeout()`, refuses private/loopback IPs for any admin-configurable URL (SSRF guard from spec 04), and never logs credentials. |

Env names are kept wherever the concept survives (`PATHAO_*`, `STEADFAST_*`,
`BD_COURIER_*`, `META_*`, `RL_*`, `OTP_*`, `REPORT_*`, `SHIPMENT_CREATING_TIMEOUT_MINUTES`,
`STUCK_PARCEL_DAYS`, `COURIER_POLL_BATCH_SIZE`, `DEFAULT_PARCEL_WEIGHT_GRAMS`). Removed:
`SUPABASE_*`, `DATABASE_URL`, `PG_POOL_MAX`, `JWT_*`, `ADMIN_*_TOKEN_TTL_*`, `REDIS_URL`,
`RATE_LIMIT_STORE`, `CORS_ALLOWED_ORIGINS`, `PORT`, `NODE_ENV`, `TRUST_PROXY_HOPS`,
`REQUEST_TIMEOUT_MS`. Renamed: `PUBLIC_SITE_URL` → `APP_URL`; `SMTP_HOST/PORT/MAIL/PASSWORD`,
`EMAIL_FROM` → `MAIL_HOST`, `MAIL_PORT`, `MAIL_USERNAME`, `MAIL_PASSWORD`, `MAIL_FROM_ADDRESS`,
`MAIL_FROM_NAME`.

## 8. SEO on Blade

- `layouts/storefront.blade.php` renders `<x-seo :title :description :canonical :image :type
  :json-ld>` in `<head>`. Controllers pass the values. Defaults come from `config('site')`.
- Titles use `page_title()` (`"{Page} | Frabrilike"`). Canonical URLs are absolute, built from
  `APP_URL` (`https://frabrilike.com`), without tracking parameters, and with pagination
  handled as today.
- Open Graph (`og:title`, `og:description`, `og:url`, `og:image`, `og:type`, `og:site_name =
  Frabrilike`) and Twitter card tags on every public page.
- JSON-LD built as PHP arrays and printed with
  `json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG)` inside
  `<script type="application/ld+json">`: `Organization` + `WebSite` (with `SearchAction`) on
  every page, `Product` + `Offer` (price in BDT, availability from stock) on product pages,
  `BreadcrumbList` on product and category pages.
- `GET /sitemap.xml` → `SitemapController` renders active categories, active products (out of
  stock still included, inactive excluded, as decided in spec 07) and static pages, cached for
  one hour in the database cache. `GET /robots.txt` → `RobotsController` (disallows `/admin`,
  `/account`, `/cart`, `/checkout`, `/api`; points to the sitemap). No static `robots.txt` in
  `public/`.
- `noindex` on account, cart, checkout, order lookup, track order results and every admin page.
- Product images get `width`/`height`, `loading="lazy"` below the fold, and descriptive `alt`.

## 9. Testing (Pest)

- `tests/Pest.php` uses `Tests\TestCase` with `RefreshDatabase` for spec folders.
  `phpunit.xml` sets `DB_CONNECTION=mysql` and `DB_DATABASE=frabrilike_test`. Tests never use
  SQLite, because the generated columns, CHECKs and uniques in §4 are part of what is tested.
- Folders keep today's spec-wise names (`tests/spec-01-auth`, `tests/spec-11-checkout`, …,
  `tests/spec-22-storage`, `tests/spec-23-conversion`, `tests/shared`). Each folder is a
  `<testsuite>` in `phpunit.xml`. Run one with `php artisan test --testsuite=spec11`.
- External APIs are faked with `Http::fake()`. Mail with `Mail::fake()`, queue with
  `Queue::fake()` where the test is about dispatching, otherwise the `sync` queue.
- Every Vitest suite in `backend/tests/` gets a Pest counterpart in the same spec folder
  before the old suite is retired. The old suite is the checklist.

## 10. Deployment to cPanel and backups

**One-time setup**

1. In cPanel, select PHP 8.3 and enable the extensions in §1. Raise `upload_max_filesize` /
   `post_max_size` to at least 8M and `memory_limit` to 256M if allowed.
2. Create the MySQL database and one user with all privileges on that database only. Check
   whether `CREATE TRIGGER` is permitted (see H-3).
3. Upload the app (git over SSH, or zip) to `~/frabrilike/laravel` (**outside** `public_html`).
   Point the domain's document root to `~/frabrilike/laravel/public`. If the host does not
   allow changing the primary domain's document root, copy `public/` into `public_html` and
   edit `index.php` to require `../frabrilike/laravel/vendor/autoload.php` and
   `bootstrap/app.php`.
4. `composer install --no-dev --optimize-autoloader` over SSH. If Composer is not available
   on the host, run it locally and upload `vendor/`.
5. Create `.env` on the server only (`APP_ENV=production`, `APP_DEBUG=false`,
   `APP_URL=https://frabrilike.com`, `APP_TIMEZONE=UTC`, DB, mail, courier, Meta and risk keys).
   Run `php artisan key:generate` once. Never commit `.env`.
6. `php artisan migrate --force`, `php artisan db:seed --force` (first install only; seeders are
   idempotent), `php artisan storage:link`. If `symlink()` is disabled, set the `public` disk
   root to `public_html/storage` instead.
7. Cron (cPanel → Cron Jobs): `* * * * * cd ~/frabrilike/laravel && php artisan schedule:run >> /dev/null 2>&1`.
8. Enable AutoSSL (or Cloudflare with Full (strict) SSL). `.htaccess` forces HTTPS.

**Every release**

1. Locally: `npm ci && npm run build` (Vite → `public/build`), `composer install --no-dev`,
   `php artisan test`.
2. Upload code + `public/build` (never `node_modules`, `.env`, `storage/app/*`).
3. On the server: `php artisan down --retry=60`, `php artisan migrate --force`,
   `php artisan config:cache && php artisan route:cache && php artisan view:cache`,
   `php artisan up`.

**Scheduler (`routes/console.php`)**

| Command | Frequency |
| --- | --- |
| `queue:work --stop-when-empty --max-time=50 --tries=3` | every minute, `withoutOverlapping()`. Jobs that must never repeat a side effect set their own `$tries = 1` (e.g. `SendMetaEvent`, spec 18). |
| `courier:poll` | every 15 minutes (configurable), `withoutOverlapping()` |
| `shipments:recover-stuck` | every 5 minutes |
| `reports:refresh` | as today's rollup schedule (hourly + nightly full day) |
| `reports:process-exports` | handled by the queue; the command remains for manual runs |
| `db:backup` | daily at 03:00 Asia/Dhaka |
| `model:prune` / `session` + cache cleanup / expired one-time codes | daily |

**Backups**

- `db:backup` runs `mysqldump --single-transaction --routines --triggers` for the Frabrilike
  database, gzips it to `storage/app/private/backups/frabrilike-YYYYMMDD.sql.gz`, keeps the last
  14 locally, and copies each dump off the server (to an SFTP or cloud storage target
  configured in `.env`). If `mysqldump` cannot be run from PHP on the host, the same command
  line goes straight into a cPanel cron entry.
- Weekly: archive `storage/app/public` and `storage/app/private` (images and payment proofs).
- cPanel's own backups are kept as a second layer, not the only one.
- Restore is rehearsed once on staging before launch (§11.9) and the steps are written into
  `docs/`.

## 11. Suggested build order

1. **Host check:** confirm every row of the §1 table, `CREATE TRIGGER`, cron frequency,
   outbound HTTPS to the courier/Meta/risk APIs, and outbound SMTP on the plan (H-1…H-6).
2. **Skeleton (spec 01):** Laravel 12 in `laravel/`, Pest, MySQL test DB, `config/site.php`,
   exceptions, request ID, security headers, Tailwind/Alpine via Vite, base layouts, health route.
3. **Schema (spec 02 + this §4):** all migrations for the final schema, enums, seeders.
   Pest tests for every generated-column unique and CHECK.
4. **Import tooling (§5):** `legacy:import` + `legacy:verify`, rehearsed against a Supabase
   export. Doing this early proves the schema mapping on real data.
5. **Auth + RBAC + security (specs 03, 04, 08):** guards, sessions, gates, limiters, uploads (06).
6. **Catalogue + storefront + SEO (05, 06, 07, 19).**
7. **Cart, coupons, shipping, checkout (09, 10, 21, 11).**
8. **State machine + admin order panel (12, 13).**
9. **Courier, tracking, risk check (14, 15, 16).**
10. **CMS, Meta, reports (17, 18, 20).**
11. **Staging rehearsal:** full import, verification, functional smoke test, backup + restore
    rehearsal, cron checks.
12. **Cut-over (§5.5)**, then after owner sign-off: retire Supabase, delete `backend/`,
    `frontend/`, `shared/`, the root `package.json` workspace and the old CI config, and move
    any still-useful docs.

## Acceptance criteria

1. Every page listed in §3.2 is served by Laravel at the same URL, renders without JavaScript
   for its content, and passes the same functional checks as the Next.js page.
2. No Node process, Redis, or supervisor is needed on the server. Removing `node_modules`
   from the server changes nothing.
3. `php artisan migrate:fresh --seed` on an empty MySQL 8 database and on MariaDB 10.6 both
   succeed, and every unique in §4.2 rejects a duplicate.
4. `legacy:verify` passes every check in §5.4 on the rehearsal import and on the cut-over import.
5. Existing customers, Managers and the Admin can sign in with their current passwords after import.
6. Every rule in `07-order-state-machine.md` §5.21 holds: the spec 12 Pest suite passes, and a
   direct status write outside `OrderStateMachine` is rejected (trigger or fallback guard).
7. Courier webhooks and the 15-minute poll update shipments idempotently. Replaying the same
   webhook twice applies it once.
8. A confirmed order produces exactly one Purchase per enabled pixel in `meta_event_log`, sent
   from the queue within about one cron cycle, with the same `event_id` as the browser event.
9. All limiters return 429 + `Retry-After` with a generic body, and the counters survive
   across PHP processes (database store).
10. Payment proofs cannot be fetched without `payment.view` (or a valid signed link), and no
    uploaded file can execute as PHP.
11. Every public page has the title, description, canonical (on `https://frabrilike.com`), Open
    Graph and JSON-LD defined in §8. `/sitemap.xml` and `/robots.txt` are served by Laravel.
12. The daily backup file appears in the backup location and has been restored once on staging.
13. The brand shown everywhere is **Frabrilike** and the canonical domain **frabrilike.com**.

## Tests required

Each item is a Pest test in `tests/spec-23-conversion/` unless it names another folder.

1. **Schema parity:** every table and column of the final PostgreSQL schema exists in MySQL
   with the mapped type (a snapshot of `information_schema` against a checked-in expected list).
2. **Generated-column uniques:** one test per row of §4.2 that has a generated column. The
   duplicate is rejected, and the allowed duplicate case is accepted (e.g. two
   non-primary images, two consumed one-time codes, two inactive carts for one customer).
3. **`status_sequence`:** each shipment status yields the ordinal in §4.4.
4. **CHECK constraints:** representative violations (negative price, percentage > 100,
   bad phone format, `expires_at <= starts_at`) are rejected by the database, not only by validation.
5. **`carts` owner rule** without the CHECK: `CartService` refuses a cart with neither customer nor token.
6. **`section_type` immutability** without the trigger (spec 17 folder).
7. **Status write guard:** a raw `DB::table('orders')->update(['order_status' => 'DELIVERED'])`
   is rejected (spec 12 folder).
8. **Password hash import:** a `$2b$` hash produced by Node's bcrypt (fixture) verifies
   after the `$2y$` rewrite, and a wrong password does not.
9. **Meta token re-encryption:** a legacy `v1:` fixture decrypts with the legacy key, and the stored value
   decrypts with `APP_KEY` to the same token.
10. **Import idempotence:** importing the fixture export twice into a fresh database yields the same
    counts. A second run on a non-empty database refuses to start.
11. **`legacy:verify` catches problems:** a changed row, a missing row, a wrong money sum, a missing
    file and a bad checksum each make the command fail.
12. **Timezone:** a timestamp exported as UTC is stored and read back unchanged, and a report day
    boundary is computed in Asia/Dhaka (spec 20 folder).
13. **Guards:** a customer session gets 401/redirect on every `/admin` route, and an admin
    session is not treated as a customer (spec 01-auth / 02-admin-rbac folders).
14. **CSRF:** a state-changing web request without a token is rejected with 419. A courier
    webhook without CSRF but with a valid token is accepted, and with an invalid token is rejected.
15. **Rate limiter store:** limiter counters persist across separate application instances
    (two kernels sharing the test database).
16. **Queue via scheduler:** `SendMetaEvent` dispatched during a `CONFIRMED` transition is not
    sent before commit and is sent by one `queue:work --stop-when-empty` run.
17. **Uploads:** a PHP file renamed `.jpg` is rejected, an EXIF-tagged JPEG is stored as WebP
    without EXIF, and a private file needs permission or a valid signed URL (spec 22 folder).
18. **SEO:** home, category and product pages contain the canonical URL on `https://frabrilike.com`,
    `og:site_name` Frabrilike and valid JSON-LD. `/sitemap.xml` excludes inactive products (spec 07 folder).
19. **Backup command:** `db:backup` produces a non-empty gzip and prunes beyond the retention count
    (with the dump binary faked).

## Open questions / assumptions

Hosting conflicts (requirements that need a decision or a check on the real plan):

- **H-1 Cron frequency.** Some shared plans allow cron only every 5 or 15 minutes. With
  5-minute cron, queued Meta sends and report exports wait up to 5 minutes and the 1-minute
  scheduler entries run less often. No requirement forbids this, but the owner should know.
- **H-2 Outbound connections.** Courier, Meta and risk APIs need outbound HTTPS, and email
  needs outbound SMTP (587/465). Some shared hosts block external SMTP. In that case use the
  host's own mail server or an HTTP mail API.
- **H-3 `CREATE TRIGGER`.** Spec 12 relies on a database trigger so that a status write
  outside the transition service is *impossible*, not just discouraged. If the host refuses
  triggers (common when binary logging is on without `SUPER`), the fallback guard in §4.4 is
  application-level only, which is weaker than the requirement as written. Owner decision needed.
- **H-4 Heavy work in requests (§11.4).** Image re-encoding still happens in the upload
  request (bounded by 5 MB and 2000 px, as today). On a slow shared CPU this may approach
  `max_execution_time`. If it does, move re-encoding to the queue and show the image as
  "processing".
- **H-5 DDoS / WAF (§11.4).** Shared hosting gives no WAF of its own. The requirement already
  assumes a CDN/WAF such as Cloudflare in front. With shared hosting this is effectively
  mandatory, not optional.
- **H-6 `symlink()` / document root.** If disabled, use the alternatives in §10 steps 3 and 6.
- **H-7 Single server.** All load (storefront, admin, cron jobs, MySQL) shares one plan's CPU
  and memory limits. Campaign traffic spikes (Eid) may hit the plan's entry-process limits.
  Nothing in the requirements needs more than one server, but the plan size should be
  reviewed before big campaigns.

Open decisions for the owner:

- **O-1** Use `datetime(6)` (UTC) instead of `timestamp` for all datetime columns, to avoid the
  2038 limit and session-timezone conversion. This spec assumes `datetime`.
- **O-2** Laravel app location: `laravel/` subfolder (assumed), or the repository root after
  the legacy folders are deleted.
- **O-3** Keep UUID primary keys (assumed, no data remapping) rather than switching to
  auto-increment integers.
- **O-4** Product search: `LIKE` substring (assumed, same behaviour as today) or a MySQL
  `FULLTEXT` index (word-based, different behaviour).
- **O-5** Whether Cloudflare is placed in front (recommended for H-5), which also decides the
  `TrustProxies` configuration.
- **O-6** Whether to migrate unexpired one-time codes / email verification tokens, or skip
  them and let users request new ones (assumed: skip, since sessions are not migrated either).
- **O-7** Retention of local backup copies (assumed 14 daily) and the off-server backup target.
