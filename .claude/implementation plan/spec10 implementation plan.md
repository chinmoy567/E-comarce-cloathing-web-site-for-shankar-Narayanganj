# Implementation Plan — Spec 10: Coupon / Discount Engine and Admin Coupon Management

## Context

Builds the Laravel coupon engine: the coupon tables, the one validator with the seven ordered checks, the calculation chain, the public validate route, the transaction-safe `recordCouponUsage()`, and the admin coupon screens. Spec: `.claude/implementation specs/10-coupon-engine-and-admin-management.md`. Reference implementation: `backend/migrations/0009_coupons.sql`, `backend/src/services/coupon/*`, `routes/admin/coupons.routes.ts`.

Facts that shape the build:

- `orders` (spec 11) carries `coupon_id`, `coupon_code`, `discount_type`, `discount_amount`, `eligible_subtotal` snapshots; the FK `orders.coupon_id → coupons.id` is added once both tables exist.
- RBAC rows for coupons already exist in the seeded catalogue (spec 02).
- The `coupon-validate` limiter is defined in spec 04.
- Guest and registered customers share one `customers` row per phone, so per-customer limits use one key.

## What this slice builds now

Schema, enums, validator, calculator, public validate route, `recordCouponUsage()` (built and tested; called by spec 11), admin CRUD with delete-vs-archive, derived display status, checkout coupon component (mounted by spec 11).

## What this slice explicitly defers (and why)

Product/category eligibility enforcement (§8.12 "optional in the first release" — schema built, controls hidden); `SPECIFIC_CUSTOMER` enforcement (§8.13 future scope).

## 1. Database migration — `database/migrations/2026_12_01_000800_create_coupon_tables.php`

- Value sets as `varchar(32)` + CHECK with `DiscountType`, `CouponStatus`, `CustomerEligibility`, `ProductEligibility` enums.
- `coupons` with `decimal(12,2)` money, `datetime(6)` UTC `starts_at`/`expires_at`, `code_normalized` generated column (`UPPER(TRIM(code))`) + `UNIQUE`, and every CHECK from the spec (expires after starts, value > 0, percentage ≤ 100, max discount only for percentage, usage counters).
- `coupon_usages` (`UNIQUE (order_id)`, index `(coupon_id, customer_id)`), `coupon_products`, `coupon_categories`.

## 2. The validation engine — `app/Services/Coupons/CouponValidator.php`

`validate(CouponValidationInput)`: the seven checks in §8.6 order, stopping at the first failure with the exact §8.22 message; expiry computed from injected server time; per-customer count at preview skipped when the guest has no phone yet, always enforced at order creation.

### The calculation chain (§8.14)

`CouponCalculator`: eligible subtotal from priced cart lines, percentage with cap, fixed amount clamped to the eligible subtotal, half-up rounding to 2 decimals with `brick/math` — the one rounding function.

## 3. `POST /api/coupons/validate`

`web` group JSON route (cart cookie, CSRF), `throttle:coupon-validate`, request carries only `code`; resolves the cart via `CartPricingService`; returns `{ valid, … }` with 200 for a rejected coupon; creates no usage and stores nothing.

## 4. `recordCouponUsage()` — §8.25

`CouponService::recordCouponUsage()`: asserts an open transaction; conditional `UPDATE coupons SET usage_count = usage_count + 1 WHERE id = ? AND (usage_limit IS NULL OR usage_count < usage_limit)`; per-customer count with `lockForUpdate()`; insert `coupon_usages`. Not called from any route in this slice; tested with a manually opened `DB::transaction()`.

## 5. Admin routes

`routes/admin.php` under `/admin/marketing/coupons` with `can:coupon.view|create|update|status|delete|usage.view`.

### Admin service rules

Normalize code before validation and storage; reject `maximum_discount_amount` on fixed-amount coupons; delete with zero usages → hard delete (audited), with usages → archive; derived `displayStatus` (`ARCHIVED`/`DRAFT`/`DISABLED`/`SCHEDULED`/`EXPIRED`/`ACTIVE`) never stored; detail shows distinct-customer count only (no identities).

## 6. Frontend

- Admin Blade views: list, create/edit (radio hides max discount for fixed amount; product/category restriction controls hidden), detail with usage vs limit and audit trail.
- Checkout coupon component (`<x-checkout.coupon-field>`, Alpine.js): apply/replace/remove, shows server messages and amounts only. Mounted by spec 11.

## 7. Security requirements

Every decision server-side; only the code comes from the client; unknown fields rejected; rate-limited validate; no usage counts or internal ids in the public response; audit on admin changes.

## 8. Tests — `tests/spec-10-coupon/`

The spec's list, including: percentage (৳2,500 → ৳500, the ৳300 cap, a rounding case such as 7.5% of ৳1,333), fixed amount clamp, shipping never an input, minimum order boundary, ordered checks and messages, case-insensitive uniqueness at the DB, last-use race (two connections, one wins), per-customer limit under concurrency, delete vs archive, derived status, guest per-customer key by phone.

## Verification

```bash
php artisan migrate
php artisan test --testsuite=spec10
```
