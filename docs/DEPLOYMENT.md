# Frabrilike: Deployment, Scheduler, Backups and Restore (cPanel)

Applies to the Laravel app in `laravel/`, hosted on one shared cPanel plan (PHP, MySQL, SSH, cron).
There is no Node, Redis or supervisor on the server. Source: spec 23 §10.

## 1. One-time setup

1. **PHP.** In cPanel → *Select PHP Version*, choose **8.3** and enable: `pdo_mysql`, `mbstring`,
   `openssl`, `tokenizer`, `xml`, `ctype`, `json`, `fileinfo`, `curl`, `gd` (or `imagick`), `zip`, `phar`,
   `zlib`. Raise `upload_max_filesize` and `post_max_size` to at least 8M, `memory_limit` to 256M.
2. **Database.** Create one MySQL database and one user with all privileges on that database only.
   Check that `CREATE TRIGGER` works (spec 23 H-3); the order-status guard prefers a trigger.
3. **Upload the app** to `~/frabrilike/laravel` (outside `public_html`), by git over SSH or a zip.
   - Set the domain's **document root** to `~/frabrilike/laravel/public`.
   - If the host will not let you change the document root: copy the contents of `public/` into
     `public_html`, and edit its `index.php` so the two paths point at `../frabrilike/laravel/vendor/autoload.php`
     and `../frabrilike/laravel/bootstrap/app.php`.
4. **Dependencies.** `composer install --no-dev --optimize-autoloader` over SSH. With no Composer on the
   host, run it locally and upload `vendor/`.
5. **`.env`** on the server only. Never commit it. Minimum:

   ```dotenv
   APP_ENV=production
   APP_DEBUG=false
   APP_URL=https://frabrilike.com
   APP_TIMEZONE=UTC
   DB_HOST=localhost
   DB_DATABASE=...        # from step 2
   DB_USERNAME=...
   DB_PASSWORD=...
   SESSION_DRIVER=database
   CACHE_STORE=database
   QUEUE_CONNECTION=database
   MAIL_*=                # SMTP of the host (or an HTTP mail API)
   TRUSTED_PROXIES=       # see section 5
   ```

   Add the courier, Meta, risk-provider and admin-seed keys from `.env.example`. Then run
   `php artisan key:generate` **once** (running it again logs everyone out and breaks encrypted values).
6. `php artisan migrate --force`, then (first install only, seeders are idempotent)
   `php artisan db:seed --force`, then `php artisan storage:link`.
   - If `symlink()` is disabled, point the `public` disk `root` in `config/filesystems.php` at
     `public_html/storage` and set its `url` to match, instead of linking.
7. **Cron.** cPanel → *Cron Jobs*, every minute:

   ```text
   * * * * * cd ~/frabrilike/laravel && /usr/local/bin/php artisan schedule:run >> /dev/null 2>&1
   ```

   Use the PHP 8.3 binary path your host shows (it may be `/opt/cpanel/ea-php83/root/usr/bin/php`).
   This is the only cron entry. It runs every scheduled task **and** drains the database queue
   (see section 3). If the host only allows 5- or 15-minute cron, queued Meta events and report
   exports wait that long (spec 23 H-1).
8. **HTTPS.** Enable AutoSSL, or Cloudflare with SSL mode **Full (strict)**. The app forces HTTPS in production.

## 2. File permissions

- Directories `755`, files `644`.
- `storage/` and `bootstrap/cache/` must be writable by the PHP user (`775` for directories if the
  default does not work). Nothing else needs write access.
- `.env` should be `600`. `storage/app/private` is never served by the web server.
- After upload, make sure the document root is `public/` so that `.env`, `storage/` and `vendor/`
  are never reachable by URL. Test: `https://frabrilike.com/.env` must return 404.

## 3. What the scheduler runs

`routes/console.php`, driven by the single cron line. Times marked *Dhaka* are Asia/Dhaka.

| Task | When |
| --- | --- |
| `queue:work --stop-when-empty --max-time=50 --tries=3` (Meta events, report exports) | every minute, no overlap |
| `shipments:recover-stuck` | every 5 minutes |
| `courier:poll` | every 15 minutes |
| `reports:refresh --days=3` / `reports:refresh` | hourly / 02:45 UTC |
| `carts:prune` | daily 03:15 UTC |
| `meta:prune-log` | daily 03:30 UTC |
| `db:backup` | daily 03:00 *Dhaka* |
| `files:backup` | Sundays 03:45 *Dhaka* |
| `housekeeping:prune` (expired one-time codes, verification tokens, sessions, cache rows) | daily 04:00 UTC |
| `model:prune` | daily 04:10 UTC |

`reports:process-exports` builds pending CSV exports immediately; the queue normally does it, so run it
by hand only if exports are stuck. Check the task list any time with `php artisan schedule:list`.
Jobs that must never repeat a side effect (for example `SendMetaEvent`) set `$tries = 1` themselves.

## 4. Backups

Policy (decision O-7): **14 daily database copies on the server, plus one copy off the server.**

- `php artisan db:backup` writes `storage/app/private/backups/frabrilike-YYYYMMDD.sql.gz`
  (`mysqldump --single-transaction --routines --triggers`, gzipped), keeps the newest
  `BACKUP_KEEP_DATABASE` (default 14) and copies the new dump off the server.
- `php artisan files:backup` archives `storage/app/public` and `storage/app/private` (product images and payment
  proofs, not the backups folder) to `frabrilike-files-YYYYMMDD.tar.gz`, keeps `BACKUP_KEEP_FILES` (default 8).
- **Off-server copy, Google Drive (free, no card).** The `gdrive` disk uploads into one Drive folder using the owner's
  OAuth refresh token (a service account has no quota on a personal Drive). One-time setup:
  1. Google Cloud Console → new project → enable *Google Drive API*.
  2. *Google Auth Platform*: fill Branding (app name, homepage, a public privacy-policy URL, authorized domains), add the
     `https://www.googleapis.com/auth/drive` scope, then **Publish app** so the status is *In production*. In *Testing*
     the refresh token expires after 7 days and the backups silently stop.
  3. *Clients* → create a **Web application** client with redirect URI `https://developers.google.com/oauthplayground`.
  4. In the OAuth Playground use your own credentials (gear icon), authorize the `drive` scope with access type *Offline*,
     exchange the code and copy the refresh token. Check the request shows your own `client_id`.
  5. Create a Drive folder and copy its ID from the URL. In the server `.env` (never in git): `GDRIVE_CLIENT_ID`,
     `GDRIVE_CLIENT_SECRET`, `GDRIVE_REFRESH_TOKEN`, `GDRIVE_FOLDER_ID` and `BACKUP_OFFSITE_DISK=gdrive`.
     Then `php artisan config:cache`.
  6. Run `php artisan db:backup`: it must print **Copied off the server** and the dump must appear in the folder under
     `frabrilike/`. Verified locally on 2026-12-01. If uploads start failing with `invalid_grant`, the token was revoked
     (for example at myaccount.google.com/permissions): repeat step 4.
- **Alternative: Cloudflare R2.** It needs a payment card on the Cloudflare account. R2 is Cloudflare's own storage and uses the S3 protocol, so the
  `r2` disk in `config/filesystems.php` is ready. One-time setup:
  1. Cloudflare dashboard → *R2 Object Storage* → create a bucket, for example `frabrilike-backups`. Keep it private.
  2. *Manage R2 API Tokens* → create a token with **Object Read & Write** on that bucket only.
     Note the Access Key ID, the Secret Access Key and the account endpoint `https://<account-id>.r2.cloudflarestorage.com`.
  3. In the server `.env` (never in git): `R2_ACCESS_KEY_ID`, `R2_SECRET_ACCESS_KEY`, `R2_BUCKET`, `R2_ENDPOINT`, and
     `BACKUP_OFFSITE_DISK=r2`. Then `php artisan config:cache`.
  4. Run `php artisan db:backup`. It must print **Copied off the server**, and the dump must appear in the bucket under
     `frabrilike/`. Download it once and restore it into a scratch database to prove it is usable.
  5. Optional: a bucket lifecycle rule that deletes objects older than 60 days, so the bucket does not grow forever.
  Without `BACKUP_OFFSITE_DISK` the command warns on every run that the dump exists only on the server. A failed
  off-server copy makes the command exit with an error and is logged; the local file is kept.
- If `mysqldump` is not on the PATH of PHP on the host, set `BACKUP_MYSQLDUMP_PATH` to its full path. If PHP cannot
  run it at all, put the same command into a cPanel cron entry instead.
- cPanel's own backups stay on as a second layer. They are not the only layer.
- Dumps contain customer data. Keep the off-server target private and encrypted at rest.

### Restore (rehearsed locally; repeat once on staging before launch)

```bash
# 1. Create an empty scratch database (never restore over the live one first)
mysql -e "CREATE DATABASE frabrilike_restore CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"
# 2. Load the dump
gzip -dc frabrilike-YYYYMMDD.sql.gz | mysql frabrilike_restore
# 3. Check: table count, the 2 order-status triggers, row counts of users/orders
mysql -N -e "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema='frabrilike_restore'"
mysql -N -e "SELECT COUNT(*) FROM information_schema.triggers WHERE trigger_schema='frabrilike_restore'"
```

To restore for real: put the site in maintenance (`php artisan down`), load the dump into the live database, run
`php artisan migrate --force`, then `php artisan up`. Restore files with `tar -xzf frabrilike-files-YYYYMMDD.tar.gz`
and copy `public/…` into `storage/app/public` and `private/…` into `storage/app/private`.
A local rehearsal on 2026-12-01 restored 58 of 58 tables, 2 triggers and the same user rows.

## 5. Cloudflare and `TrustProxies`

H-5: shared hosting has no WAF, so Cloudflare in front is effectively required.

- Without configuration the app trusts **no** proxy, so behind Cloudflare every visitor would look like one
  Cloudflare IP and the per-IP rate limits would hit everyone together.
- Set `TRUSTED_PROXIES` in `.env`: either Cloudflare's published IP ranges (comma-separated CIDRs, from
  `cloudflare.com/ips`), or `*` **only** if the origin firewall accepts traffic from Cloudflare alone. With `*` and
  an open origin, anyone could forge `X-Forwarded-For` and dodge rate limits.
- Cloudflare: SSL mode Full (strict), "Always use HTTPS" on, and do not cache `/admin`, `/account`, `/checkout`
  or `/api` paths.
- Check after setting: the audit log and login throttling should show visitors' own IPs.

## 6. Every release

1. Locally: `npm ci && npm run build` (Vite writes `public/build`), `composer install --no-dev`, `php artisan test`.
2. Upload code and `public/build`. Never upload `node_modules`, `.env`, or `storage/app/*`.
3. On the server:

   ```bash
   php artisan down --retry=60
   php artisan migrate --force
   php artisan config:cache && php artisan route:cache && php artisan view:cache
   php artisan up
   ```

4. Smoke test: home page, one product, a login, and `php artisan schedule:list`.

## 7. Troubleshooting

| Symptom | Check |
| --- | --- |
| Meta events or CSV exports never arrive | The cron line is missing or wrong PHP path. Run `php artisan schedule:run` by hand. Look at `failed_jobs`. |
| 500 after a release | `php artisan config:clear`, then re-cache. Check `storage/logs/laravel.log`. |
| Backups missing | `php artisan db:backup` by hand shows the error. Usually `mysqldump` path or permissions. |
| Everyone rate-limited together | `TRUSTED_PROXIES` is empty behind Cloudflare (section 5). |
| Images 404 | `storage:link` missing, or use the `public_html/storage` fallback (section 1, step 6). |
