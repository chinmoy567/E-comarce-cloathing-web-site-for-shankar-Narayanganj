# Go-live runbook (Step 25): server deploy, rehearsal, cut-over, rollback

Decisions (owner, 2026-12-01): SSH access (owner runs the server commands); Laravel in the
`laravel/` layout at `~/frabrilike/laravel`; no Cloudflare (leave `TRUSTED_PROXIES` empty); skip
unexpired one-time codes and verification tokens (O-6); keep 14 daily backups, off-server target
decided after launch (O-7); the owner fills the server `.env` (secrets never go through Claude).

Reference: `docs/DEPLOYMENT.md` (setup, scheduler, backups), `docs/GO_LIVE_CHECKLIST.md` (import
runbook, smoke test), spec 23 §5.5.

## 1. Build the artifact (done locally, nothing live touched)

```bash
cd laravel
npm ci && npm run build                 # Vite -> public/build (local only)
git archive HEAD:laravel | tar -x -C release/   # tracked files only: no .env, no node_modules
cp -r public/build release/public/build
cd release && composer install --no-dev --optimize-autoloader
rm -rf tests phpunit.xml package*.json vite.config.js tailwind.config.js
# zip everything inside release/ (include hidden .env.example)
```

Do **not** run `config:cache`, `route:cache` or `view:cache` locally: they would bake the local
`.env` into the files. Run them on the server after `.env` is filled.

## 2. Server setup (owner, over SSH; first time)

1. cPanel, Select PHP Version: 8.3 and the extensions in `DEPLOYMENT.md` §1; `upload_max_filesize`
   and `post_max_size` at least 8M, `memory_limit` 256M.
2. Create **two** MySQL databases and users (each user on its own database only): `frabrilike_stage`
   (rehearsal) and `frabrilike_live`. Check `CREATE TRIGGER` works (spec 23 H-3).
3. Upload and unzip to `~/frabrilike/laravel` (outside `public_html`).
4. `cp .env.example .env`, fill it yourself: `APP_ENV=production`, `APP_DEBUG=false`,
   `APP_URL=https://frabrilike.com`, `APP_TIMEZONE=UTC`, DB, `SESSION_DRIVER=database`,
   `CACHE_STORE=database`, `QUEUE_CONNECTION=database`, SMTP, courier keys, Meta, `TRUSTED_PROXIES=`
   (empty). Then `chmod 600 .env` and run `php artisan key:generate` **once**.
5. Permissions: directories 755, files 644, `storage/` and `bootstrap/cache/` writable (775 if needed).
6. Document root: `~/frabrilike/laravel/public`. If the host will not allow it, copy `public/` into
   `public_html` and edit `index.php` (see `DEPLOYMENT.md` §1 step 3).
7. `php artisan storage:link` (or the `public` disk root option if `symlink()` is disabled).
8. Cron, every minute: `* * * * * cd ~/frabrilike/laravel && /path/to/php8.3 artisan schedule:run >> /dev/null 2>&1`
9. After `.env` is final: `php artisan config:cache && php artisan route:cache && php artisan view:cache`.
10. Check: `https://<host>/.env` and `/storage/` listings return 404; `/api/health` returns 200.

## 3. Rehearsal on the server (database `frabrilike_stage`, never the live one)

Follow the import runbook in `GO_LIVE_CHECKLIST.md` (migrate:fresh, only the four reference
seeders, `legacy:import` with `META_TOKEN_ENCRYPTION_KEY` set for that command only, `legacy:verify`
all green, then `HomepageSeeder`). Never run `queue:work` or the scheduler on a copy holding the real
Meta token.

Backup restore (spec 23 acceptance 12): `php artisan db:backup`, then restore the dump into a scratch
database (`DEPLOYMENT.md` §4) and compare table count, the 2 triggers and row counts. Confirm
`db:backup` also runs from the cron entry (check `storage/app/private/backups/` the next morning).

## 4. Cut-over window (spec 23 §5.5). Every live action needs the owner's "yes"

1. Old site: maintenance mode. 2. Final export from Supabase (read-only). 3. Point `.env` DB at
`frabrilike_live`, run the import runbook, `legacy:verify` **all green** (any red: stop, rollback).
4. Switch DNS / document root to Laravel. 5. Watch `storage/logs` and the site. 6. Smoke test
(`GO_LIVE_CHECKLIST.md`). 7. Enable the scheduler only now (real Meta token live).

## 5. Rollback (keep ready until the owner confirms the site works)

Point DNS (or the document root) back to the old deployment and take it out of maintenance mode.
Supabase was only read. Re-enter by hand any orders placed on the new site in the meantime.
