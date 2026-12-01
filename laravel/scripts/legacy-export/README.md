# Legacy export and import (spec 23 §5)

Moves the data from the old Supabase (PostgreSQL) site into this MySQL database. Supabase is only
ever **read**.

## 1. Export (developer machine, never the shared host)

```powershell
$env:SUPABASE_DB_URL = 'postgresql://...'          # set in your own shell, never in a file
$env:SUPABASE_URL = 'https://<project>.supabase.co'
$env:SUPABASE_SERVICE_ROLE_KEY = '...'
.\laravel\scripts\legacy-export\export.ps1 -OutDir C:\exports\rehearsal-1
```

You need `psql` on PATH. The export folder holds `manifest.json`, one CSV per table and
`files/<legacy bucket>/<object path>`. Use a new folder for every export. For the real cut-over,
put the old site in maintenance mode first.

`refresh_tokens` and `schema_migrations` are not exported (everyone signs in again). Only live
`one_time_codes` and `email_verification_tokens` are exported (open decision O-6).

## 2. Import (a freshly migrated database)

```powershell
cd laravel
php artisan migrate:fresh
# seed the reference data only (the full --seed adds homepage sections, which the import refuses):
foreach ($s in 'PermissionSeeder','GeographySeeder','CourierSeeder','ShippingZoneSeeder') { php artisan db:seed --class=$s --force }
$env:META_TOKEN_ENCRYPTION_KEY = '<the legacy key>'   # only this one run; unset it afterwards
php artisan legacy:import C:\exports\rehearsal-1
```

- Refuses a database that already has rows (users, orders, and so on). Seeded permissions, couriers,
  shipping zones and geography are allowed; the export replaces them.
- All tables load in **one transaction**: a bad row means nothing was imported.
- `--skip-files` imports rows only. `--drop-total-check` drops `orders_total_composition_check`
  when old orders break it (the command lists them first; show the list to the owner).
- `$2b$` password hashes become `$2y$`. Meta tokens are decrypted with the legacy key and saved
  again with `APP_KEY`.

(After `legacy:verify` passes, run `php artisan db:seed --class=HomepageSeeder` so the homepage is not empty.)

## 3. Verify

```powershell
php artisan legacy:verify C:\exports\rehearsal-1
```

Checks row counts, money sums, a random sample of 25 rows per table (every row of `permissions`,
`couriers`, `shipping_zones`, `shipping_rates`, `meta_pixels`) against the CSV, orphan foreign
keys, coupon `usage_count`, one shipment per order, the order total rule, shipment
`status_sequence`, and stored files. Exit code 1 means do not cut over. `--seed=N` repeats the
sample. `--skip-files` pairs with an import done with `--skip-files`.

The functional smoke test (§5.4 step 6: logins, guest lookup, a test order, Meta test events) is
done by hand on the staging copy.

Product images, category images and homepage images keep their old Supabase URLs in
`product_images.storage_path`, `categories.image_url` and so on. Those URLs need a decision before
cut-over (see the open items in the Step 4 report).
