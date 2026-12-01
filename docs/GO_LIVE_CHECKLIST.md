# Go-live checklist (Step 24 result, for the owner)

Based on the staging practice run of 2026-12-01 (export of the live Supabase data, import into a
separate MySQL database, `legacy:verify` all green). Step 25 walks through these with the owner.

## Before cut-over

- [ ] Hosting confirmed (spec 23 H-1 to H-7): PHP 8.3 + extensions, MySQL 8, SSH, cron, outbound HTTPS and SMTP, `CREATE TRIGGER` allowed, symlink or document-root option.
- [ ] Decide O-2 .. O-7 in spec 23 (Laravel folder location, Cloudflare in front, one-time codes, backup retention and off-server target).
- [ ] `.env` on the server filled in: `APP_URL=https://frabrilike.com`, `APP_KEY`, DB, SMTP, courier keys, Meta, `TRUSTED_PROXIES`.
- [ ] Rehearse the whole import on the server once more (it takes minutes at today's size: about 2,100 rows).
- [ ] Restore a backup once on staging (spec 23 acceptance 12).

## Import runbook (what the rehearsal taught us)

1. `php artisan migrate:fresh --force`
2. Seed **only the reference data**: `db:seed --class=PermissionSeeder`, `GeographySeeder`, `CourierSeeder`, `ShippingZoneSeeder`. Do **not** run the full `--seed`: `HomepageSeeder` adds homepage sections and the importer refuses a database that already has rows in those tables.
3. Set `META_TOKEN_ENCRYPTION_KEY` (the legacy key) for this one command only, then `php artisan legacy:import <export folder>`; unset it afterwards.
4. `php artisan legacy:verify <export folder>` (with the same key set, so Meta tokens are compared). Every check must pass.
5. **After verify**, run `php artisan db:seed --class=HomepageSeeder` so the homepage is not empty (the old site had no homepage sections).
6. Product, category and homepage images still point at their old Supabase URLs: the live data had 0 stored files, but check again on the final export.
7. Never queue-process on a staging copy that holds the real Meta token (`queue:work`), or test events go to the real pixel.

## Smoke test on the new site (do on staging, then right after the switch)

- [ ] Admin, both Managers and a customer sign in with their existing passwords.
- [x] A Manager is refused on Managers, Reports, Shipping settings, Meta Tracking (browser, 2026-12-01: both managers get 403 by URL and the menu hides them). Repeat on staging.
- [ ] Place a COD order and a bKash order, confirm, verify payment; order panel updates.
- [ ] Create one courier parcel with the real courier (owner approves each), check tracking and the guest lookup.
- [ ] Meta Pixel / Conversions API test event code shows PageView and Purchase with the same `event_id`.
- [x] Homepage builder, campaigns, coupons, reports (and CSV export) load (browser, 2026-12-01: add, edit, reorder, preview, publish, create, edit, deactivate and the CSV download all worked locally). Repeat on staging.
- [ ] Phone width check on the real devices (not done in the automated run).
- [ ] `/sitemap.xml`, `/robots.txt`, canonical `https://frabrilike.com`.

## Rollback

Point DNS back to the old deployment and take it out of maintenance mode. Supabase is untouched (only ever read). Re-enter by hand any orders placed on the new site in the meantime.

## Browser results, 2026-12-01 (local database)

- Manager 1 and Manager 2: 403 on Managers, Reports, Shipping, Meta Tracking, Courier settings, Audit log, Homepage and Campaigns; menu hides them; orders, customers, products and coupons open; no console errors.
- Admin: homepage section add, edit, move up, publish (shows on the public home page), delete; campaign create and edit; coupon create, activate, edit, deactivate; reports page and the sales-trend CSV (200, text/csv, attachment, 31 lines, last row equals the on-screen day); shipping zone list and editor; Meta Tracking add pixel with a fake token (token shown as Saved, not in the page HTML), then remove; courier settings. No console errors.
- Visitor: a valid coupon applied in the cart (10 percent off 1,200 gave 120) and is carried into checkout; guest order lookup with a real order renders; Track Order with a bad id shows the not-found message.
- Not checked in the browser: payment confirm or reject as a manager (no order was waiting for verification; covered by the RBAC and order-panel Pest tests), the checkout discount line after choosing a district.
- Customer 2 and Customer 3 do not exist in the local database.
- Meta CSP: the Pixel's own error beacon (`connect.facebook.net` as an image) stays blocked. Tracking images go to `www.facebook.com`, which is allowed. Reason and test: commit 0a3317c.
- Phone: the logo and the footer links are now 44px tall at phone width (d6387ef). The window could not be resized to 390px in this browser, so this was checked from the compiled CSS (`max-md` rules only, desktop unchanged) and a Pest test, not by measuring a 390px render.

## Found and fixed during the practice run

- Manifest written by Windows PowerShell had a UTF-8 BOM; the importer now accepts it and the export script writes it without one.
- `user_permissions.granted_by` was loaded as null (the column is NOT NULL).
- `orders.bkash_transaction_id` is now compared exactly (like PostgreSQL), so two legacy test orders (`<script>`, `<SCRIPT>`) import.
- Older orders have no shipment row; the app treats that as NOT_CREATED, so the verify check now only fails on more than one.

## Spec 23 acceptance criteria (checked 2026-12-01)

Pass / Fail / Not verified. "Test" means a Pest test that passes in the full suite. Nothing here is signed off
by the owner yet.

| # | Criterion | Result | Evidence |
| --- | --- | --- | --- |
| 1 | Every §3.2 page is served by Laravel at the same URL, renders without JavaScript, passes the same checks as the Next.js page | **Pass for the public pages** (by source comparison), **Not verified side by side** | Method: the old frontend cannot run here (`frontend/node_modules` is empty and its pages call the Express API on Supabase), so each old `frontend/src/app/**/page.tsx` metadata block was compared with the rendered Blade page (title, description, canonical, robots). Real differences found and fixed (commit 0082606, `OldPageParityTest`): cart, order lookup, track order, login, register and forgot password had no meta description or canonical, and `/products` was titled All products instead of Shop. Earlier fixes: old `?token=` verify-email links and `GET /account/addresses` (341bf78). Accepted differences: account page titles use sentence case (My account, not My Account) and login, register and the cart are now `noindex` where the old site left them indexable (stricter, on purpose); account and admin pages need a sign-in, so only their URLs and Blade titles were checked, not a rendered side-by-side. |
| 2 | No Node, Redis or supervisor on the server | **Pass** (by inspection) | No `app/` code calls Node; Vite output in `public/build` is built locally. Not tested by deleting `node_modules`. |
| 3 | `migrate:fresh --seed` on MySQL 8 and MariaDB 10.6; every §4.2 unique rejects a duplicate | **Pass** on MySQL 8.4.9 and on MariaDB 10.6.21 | MySQL: scratch database, 58 tables, 47 permissions, live database untouched. MariaDB 10.6.21 (portable zip, port 3307): `migrate:fresh --seed` first **failed** (error 1901: MariaDB refuses an indexed generated column that reads a `CHAR(36)` column directly, in 5 migrations). Fixed with `TRIM()` around the base column (no-op for uuids, commit 727ed53); the importer also now treats MariaDB `json_valid` LONGTEXT columns as json. All 197 spec-23 tests pass on both servers (the tests now accept MariaDB's CHECK error 4025, int display widths and json-as-longtext). Uniques: `GeneratedColumnUniquesTest`. |
| 4 | `legacy:verify` passes every check on the rehearsal import and the cut-over import | **Pass for the rehearsal, Not verified for the cut-over** | Rehearsal result recorded in this file (all green). The cut-over import has not happened. |
| 5 | Customers, Managers and Admin sign in with their current passwords after import | **Pass locally, Not verified after the cut-over import** | Browser, local database: Admin, `manager_test1`, `manager_test2` and Customer 1 all sign in with the passwords in `userid_password.md`. The earlier `manager_test1` refusal was not a password problem: the User ID field was prefilled with a previous value and the typed text was appended (the hashes verify). Customers 2 and 3 do not exist in the local database, so they could not be tried. Test: `$2b$` hash verifies after the `$2y$` rewrite (`LegacyImportTest`). Must be re-checked on the staging import. |
| 6 | Every §5.21 rule holds; a direct status write is rejected | **Pass** | `spec-07-order-state-machine` suite, `StatusWriteGuardTest`; one browser confirm dropped stock from 10 to 9 once. |
| 7 | Courier webhooks and the poll are idempotent | **Pass** | `CourierSyncTest` ("a webhook and a poll reporting the same transition apply it once"), webhook cases in `spec-14` / `spec-15`. No real courier was called. |
| 8 | A confirmed order produces exactly one Purchase per enabled pixel, sent from the queue, same `event_id` as the browser event | **Pass in tests, Not verified with a real send** | Tests: `PurchaseEventTest` (one per pixel with `Http::fake`, one shared `purchase:<order number>` id, the queued Purchase is sent only by one `queue:work --stop-when-empty` run) and a new test (fc9b7dc) that every pixel's server `event_id` equals the id the confirmation page hands the browser Pixel. Browser: the guest lookup page for a confirmed order carries `data-purchase-pixel="purchase:FBK-20261201-5YS47M"`. **Not done on purpose:** a real send to Meta. The local database holds about 100 queued `SendMetaEvent` jobs and `.env` holds a live token, so `schedule:run` and `queue:work` were not run (the CSV export job was run directly instead). |
| 9 | Limiters return 429 + `Retry-After`; counters survive across PHP processes | **Pass** | `RateLimitTest` (database cache store, "shared store" case). |
| 10 | Payment proofs need `payment.view` or a signed link; no upload can run as PHP | **Pass** | `spec-22-storage` (`StorageServiceTest`, `ProductImagesTest`); the private file route has the `signed` middleware. |
| 11 | Every public page has title, description, canonical, Open Graph, JSON-LD; sitemap and robots from Laravel | **Pass** | `SeoComponentTest`, `StorefrontSeoTest`; `/sitemap.xml` and `/robots.txt` return 200. |
| 12 | Backup file appears and has been restored once | **Pass on this machine, Not verified on staging** | `php artisan db:backup` wrote a 68 KB gzip; it restored into a scratch database with equal row counts (orders 8, items 9, customers 7, users 4, products 5, variants 5, shipments 8, permissions 47) and 58 tables. The daily cron run on the real host is not checked. |
| 13 | Brand is Frabrilike, domain frabrilike.com | **Pass** | No old spelling or placeholder brand in `app/`, `resources/`, `config/`, `routes/`; `SeoComponentTest` checks `og:site_name`. |

### Tests required (spec 23)

| # | Test | Result | Where |
| ---: | --- | --- | --- |
| 1 | Schema parity | Pass | `spec-23-conversion/SchemaParityTest` |
| 2 | Generated-column uniques | Pass | `GeneratedColumnUniquesTest` |
| 3 | `status_sequence` | Pass | `StatusSequenceTest` |
| 4 | CHECK constraints | Pass | `CheckConstraintsTest` |
| 5 | `carts` owner rule without CHECK | Pass | `spec-09-cart-wishlist/CartMergeTest` |
| 6 | `section_type` immutability | Pass | `spec-13-homepage-cms/SectionTypeImmutableTest` |
| 7 | Status write guard | Pass | `spec-07-order-state-machine/StatusWriteGuardTest` |
| 8 | Password hash import | Pass | `LegacyImportTest` |
| 9 | Meta token re-encryption | Pass | `LegacyImportTest` |
| 10 | Import idempotence | Pass | `LegacyImportTest` |
| 11 | `legacy:verify` catches problems | Pass | `LegacyVerifyTest` |
| 12 | Timezone | Pass | `LegacyImportTest` (UTC round trip), `spec-20-analytics-reports/ReportsApiTest` (Dhaka day) |
| 13 | Guards | Pass | `spec-06-rbac/AdminAuthTest`, `spec-01-auth/CustomerAuthTest` |
| 14 | CSRF | Pass | `shared/CsrfTest` (419); webhook routes sit outside CSRF and need the provider secret (`spec-14`, `spec-15`) |
| 15 | Rate limiter store | Pass | `spec-04-security/RateLimitTest` ("shared store") |
| 16 | Queue via scheduler | Pass | `spec-08-analytics-meta/PurchaseEventTest` (new, runs `queue:work --stop-when-empty`); schedule entry in `BackupAndSchedulerTest` |
| 17 | Uploads | Pass | `spec-22-storage` |
| 18 | SEO | Pass | `shared/SeoComponentTest`, `spec-07-storefront/StorefrontSeoTest` |
| 19 | Backup command | Pass | `BackupAndSchedulerTest` |

Legacy test mapping: see `docs/LEGACY_TEST_MAPPING.md`.
