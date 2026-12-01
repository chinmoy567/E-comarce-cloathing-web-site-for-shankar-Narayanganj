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
- [ ] A Manager is refused on Managers, Reports, Shipping settings, Meta Tracking.
- [ ] Place a COD order and a bKash order, confirm, verify payment; order panel updates.
- [ ] Create one courier parcel with the real courier (owner approves each), check tracking and the guest lookup.
- [ ] Meta Pixel / Conversions API test event code shows PageView and Purchase with the same `event_id`.
- [ ] Homepage builder, campaigns, coupons, reports (and CSV export) load.
- [ ] Phone width check on the real devices (not done in the automated run).
- [ ] `/sitemap.xml`, `/robots.txt`, canonical `https://frabrilike.com`.

## Rollback

Point DNS back to the old deployment and take it out of maintenance mode. Supabase is untouched (only ever read). Re-enter by hand any orders placed on the new site in the meantime.

## Found and fixed during the practice run

- Manifest written by Windows PowerShell had a UTF-8 BOM; the importer now accepts it and the export script writes it without one.
- `user_permissions.granted_by` was loaded as null (the column is NOT NULL).
- `orders.bkash_transaction_id` is now compared exactly (like PostgreSQL), so two legacy test orders (`<script>`, `<SCRIPT>`) import.
- Older orders have no shipment row; the app treats that as NOT_CREATED, so the verify check now only fails on more than one.
