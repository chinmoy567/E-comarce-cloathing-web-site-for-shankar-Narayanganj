# Frabrilike: Laravel Build Prompts (Step by Step)

This file turns the old Express / Next.js / PostgreSQL site into the Laravel 12 + Blade +
MySQL site, one step at a time. The order follows
`.claude/implementation specs/23-laravel-mysql-conversion.md` §11.

## How to use this file

1. Open a **new Claude Code session** for each step. Each step is big, and a fresh session
   keeps Claude focused.
2. Copy the prompt block for the step and paste it to Claude. It is always this short form:

   ```text
   Do Step N from docs/LARAVEL_BUILD_PROMPTS.md.
   ```

   The full instructions for every step are below, so the short form is enough. The longer
   prompt block under each step does the same thing, in case you want to paste more.
3. Wait until Claude finishes and gives you the **step report** (see "Standing rules", rule 9).
   Read the report. Go to the next step only when it says:
   - all tests pass,
   - the browser check passed,
   - the work is committed and pushed.
4. If Claude says it is blocked or something failed, fix that first. **Do not skip steps.**
   Every step depends on the steps before it.
5. Tick the step in the checklist at the bottom of this file (or ask Claude to tick it).

---

## Standing rules (Claude must follow these in EVERY step)

Claude: read and follow all of these rules before you start any step.

### 0. How to work (autonomy and reporting)

- Never ask the user for permission. All permissions are already granted. Make the sensible
  decision yourself and keep going. (Rule 9 still applies: stop only when truly blocked.)
- Work like a senior software engineer with 15 years of experience who has built this kind
  of system many times.
- Do not stop part-way. Finish the **whole** step first: build, test, browser check, commit
  and push.
- **Never stop the task until the step is completed.** Do not pause for confirmation, do not
  ask "should I continue?", and do not hand back a half-done step. The user has granted
  every permission and trusts your engineering judgment. When a decision is needed (design
  choice, naming, library, edge case, a spec gap), decide it yourself based on your
  experience, the requirement docs and the existing architecture, note the decision in the
  step report, and keep going.
- When something fails (a test, a migration, a server, a login rate limit, a tool error),
  diagnose it and fix it yourself, then continue. Stopping is allowed only when work is
  impossible without something only the user can supply (a missing secret or API key, a
  credential not in `userid_password.md`, or a real conflict between requirement files).
  Even then, finish everything that does not depend on it first.
- When the step is complete, send the user a message saying the step is completed. Then the
  user can tell you to move to the next step.
- **After every completed step, also send the user a notification** (after the commit and
  push, and the progress checklist tick). It must appear **on the Windows desktop**. Run:
  `powershell -ExecutionPolicy Bypass -File scripts/notify-desktop.ps1 -Message "Step N completed: <step name>. Tests pass, pushed <commit hash>."`
  This works in the normal session and in a headless `claude -p` run. Keep the message
  short. Never put secrets or passwords in it. A failed notification must not block or
  undo the step. Mention it in the step report and carry on.
- Only report steps that are actually built. If a step is not built yet, do not show it as
  done or list it as complete.

### 1. Read first

- Read `.claude/CLAUDE.md` and follow it.
- Read the step's implementation spec in `.claude/implementation specs/`, and every
  requirement section it cites in `.claude/project requirment documents/`.
- Read the parts of `23-laravel-mysql-conversion.md` that the step names (module mapping §3,
  schema mapping §4, auth/sessions §6, integrations §7, SEO §8, tests §9).
- Read the legacy code for this feature in `backend/`, `frontend/` and `shared/`, and the
  legacy Vitest tests in `backend/tests/`. They are the **reference for behaviour**. The
  requirement files win if the legacy code disagrees with them. Tell the user about any
  disagreement you find.
- Load the matching skills before you write code: `backend`, `database`, `frontend`,
  `design`, `security`, `seo`, `test`.

### 2. Check where we are

- Run `git status` and `git log --oneline -10`.
- Check that the previous step is finished (see the checklist at the bottom). If it is not,
  **stop and tell the user**. Do not start this step.
- Start MySQL if it is not running: `C:\Users\chinmoy\devtools\start-mysql.bat`.
  The dev database is `frabrilike`, the test database is `frabrilike_test`. The database
  passwords are in `C:\Users\chinmoy\devtools\mysql-credentials.txt`. Never print them,
  and never commit them.

### 3. Scope

- Build **only** what this step lists. Do not build ahead, and do not add features that no
  requirement asks for.
- All Laravel code goes in `laravel/`. Do not change the legacy `backend/`, `frontend/` or
  `shared/` folders. They are read-only reference.
- Follow the fixed stack in CLAUDE.md §2: PHP 8.3, Laravel 12, Blade, Tailwind, Alpine.js,
  MySQL 8, Pest. Database queues, cache and sessions. No Redis, no Node at runtime.
- Never guess an external API. Use the official documentation (CLAUDE.md §6).

### 4. Tests (automated)

- Write Pest tests for everything you build. The spec's `## Tests required` and
  `## Acceptance criteria` lists are the contract. Every item gets a test, or an explicit
  note saying why not.
- Port every matching legacy Vitest case from `backend/tests/spec-XX-*/` to Pest.
- Put the tests in `laravel/tests/` in a folder with **the same name as the legacy test
  folder** they port from (for example `tests/spec-09-cart-wishlist/`). If there is no legacy
  folder, create `tests/spec-NN-short-name/` using the implementation spec number. Register
  each new folder as a test suite in `laravel/phpunit.xml`, and add it to
  `laravel/tests/TEST_ORGANIZATION.md` (CLAUDE.md §10).
- Tests run against the **test database** `frabrilike_test` only, never the dev or live
  database.
- Run the step's suite, then the **whole** suite (`php artisan test`). Everything must be
  green. If an earlier test breaks, fix it before you continue.

### 5. Tests (in the real browser)

After the automated tests pass, check the website by hand in the browser:

- Build the front-end assets: `npm run build` in `laravel/` (or `npm run dev` while you work).
- Start the site: `php artisan serve` in `laravel/`, then open `http://127.0.0.1:8000`.
- Use the Claude in Chrome tools (load the `claude-in-chrome` skill first). Open a new tab.
- Click through **everything this step built**, as a real user would. Check:
  - pages load with no errors (no 500 page, no errors in the browser console),
  - forms work, validation messages show, and success messages show,
  - the layout works on a phone-size window as well as desktop,
  - things that should be blocked really are blocked (for example a Manager without a
    permission gets refused, and a logged-out user gets sent to the login page).
- Also re-check the main pages from earlier steps quickly, so nothing old broke.
- Take screenshots of the key screens and mention them in the report.

### 6. Logging in during browser tests

- For **any** login, take the user ID and password **only** from `userid_password.md` in the
  project root. Read that file first.
- Use the account for the role you are testing: Admin, Manager (`manager_test1`,
  `manager_test2`), or Customer.
- Never guess or invent passwords. Never reset or change a password unless the user asks.
- Always log in with the credentials from `userid_password.md`, every time, so you do not
  cause failed attempts in the first place.
- If login is blocked by **rate limiting or lockout** (429, "too many attempts"), **do not
  wait and do not stop**. Run `php artisan cache:clear` (the counters live in the database
  cache store, so a restart alone does not reset them), restart the dev server and every
  related process, then log in again with the same credentials. Do this on your own.
- If login fails for any other reason (wrong password, account missing), **stop and tell
  the user**. Never try guessed passwords.
- If the role you need is not in the file, ask the user.
- **Never print a password** in chat, in commits, in code, in test files, or in logs. Refer
  to accounts only by role or user ID.
- Those accounts must exist in the dev database first. Before Step 4 (the import), create
  them with a seeder or tinker, using the passwords from `userid_password.md`. Read the
  passwords from the file when you run the command, and never write them into the seeder
  code or any committed file.

### 7. Commit and push after every small change

- After **every** small finished change (for example one migration plus its test, or one
  page plus its test), run the tests. If they pass, commit and push.
- One small, focused commit per change, with a clear message, such as
  `feat(cart): add server-side cart service` or `test(coupon): port usage-limit tests`.
- End every commit message with the attribution line from the system reminder, if there is one.
- Before every commit, check `git status` and `git diff --staged`. **Never commit** `.env`,
  `.env.testing` with real secrets, API keys, tokens, `mysql-credentials.txt`, or anything
  else with a password in it.
- Stage only the files you changed, by explicit path. Never use `git add -A` or `git add .`.
- Push right after each commit: `git push`. A change is not done until it is pushed.
- Never force-push, never rewrite history, and never use `--no-verify`.
- If a commit or push fails, stop, fix the cause, or tell the user. Do not work around it.

### 8. Safety with real outside services

- Do **not** create real courier parcels (Pathao or Steadfast), send real Meta events to the
  live pixel, send real SMS, or email real customers unless the user says yes first.
  In tests, fake every outside call with `Http::fake()`.
- Do not run anything that changes or deletes the live Supabase data.

### 9. Step report (write this at the end of every step)

When the step is done, give the user a short report:

1. **Built:** what now exists (pages, routes, tables, services).
2. **Automated tests:** the commands you ran and the pass/fail counts, step suite and full suite.
3. **Browser check:** what you clicked through, which account roles you used (no passwords),
   and what you saw. Name anything that failed.
4. **Commits:** the commit hashes and messages, and confirmation that they were pushed.
5. **Not done / differences:** anything left out, anything that differs from the spec, and why.
6. **Questions:** anything the user must decide.
7. **Next:** "Ready for Step N+1", or what must be fixed first.

Then tick the step in the checklist at the bottom of this file, and commit and push that change.

If you get blocked at any point (a missing decision, a failing service, a failing login, a
conflict between requirements), **stop and ask the user**. Do not guess.

---

## Step 0: Decisions and host check (YOU do this, not Claude)

Before Step 1, find out these things from the hosting company or cPanel, and decide the
open questions. Spec 23 already assumes a sensible default for each one. If you accept the
defaults, just tell Claude "use the defaults in spec 23" in Step 1.

**Ask the host (spec 23 H-1 to H-7):**

- [ ] PHP 8.3 is available, with extensions pdo_mysql, mbstring, intl, gd, zip, fileinfo,
      openssl, curl.
- [ ] MySQL 8 (or MariaDB 10.6+) is available.
- [ ] SSH access.
- [ ] A cron job can run **every minute** (H-1).
- [ ] Outbound HTTPS to the Pathao, Steadfast, Meta and risk-check APIs is allowed, and
      outbound SMTP (port 587 or 465) is allowed (H-2).
- [ ] The database user can run `CREATE TRIGGER` (H-3).
- [ ] PHP `symlink()` is allowed (H-6).

**Decide (spec 23 O-1 to O-7). Defaults in brackets:**

- [ ] O-1 Date columns [`datetime`, stored in UTC]
- [ ] O-2 App folder [`laravel/`]
- [ ] O-3 Primary keys [keep UUIDs]
- [ ] O-4 Product search [`LIKE`, same as today]
- [ ] O-5 Cloudflare in front of the site [yes, recommended]
- [ ] O-6 Old one-time codes [do not migrate]
- [ ] O-7 Backups [14 daily copies, plus one copy off the server]

---

## Step 1: Laravel skeleton and foundation (spec 01)

```text
Do Step 1 from docs/LARAVEL_BUILD_PROMPTS.md.

Follow all the Standing rules in that file. Build the Laravel foundation in laravel/,
following .claude/implementation specs/01-repo-foundation-and-api-conventions.md and
spec 23 §1, §2 and §9. Use the spec 23 defaults for the open questions unless I said
otherwise.
```

**What Claude builds:**

1. Commit the current `laravel/` scaffold as it is (first commit), then push.
2. Install Pest. Set up `.env.example` and a local `.env.testing` that point at the
   `frabrilike_test` database. Add the `_test` database guard to `tests/TestCase.php`.
   Add `Http::preventStrayRequests()`.
3. `config/site.php` with the brand name Frabrilike, the domain frabrilike.com, the
   canonical URL and contact defaults. `APP_TIMEZONE=UTC`.
4. MySQL settings: InnoDB, `utf8mb4` / `utf8mb4_unicode_ci`, strict mode. Database
   drivers for queue, cache and sessions.
5. The error format, the request ID middleware, security headers, and the
   Form Request and pagination conventions from spec 01.
6. Tailwind and Alpine.js through Vite (built locally only). Base Blade layouts for the
   storefront and the back office, using the design tokens from the `design` skill.
   An `<x-seo>` component placeholder.
7. A health route.
8. Tests in `tests/shared/` (and spec 01's own folder) for everything in spec 01
   "Tests required".

**Browser check:** the home page placeholder and the health route load. The page title says
Frabrilike. The layout works at phone width. No console errors.

---

## Step 2: Core schema: identity, addresses, permissions, audit log (spec 02)

```text
Do Step 2 from docs/LARAVEL_BUILD_PROMPTS.md.

Follow all the Standing rules. Build the core schema from
.claude/implementation specs/02-core-schema-identity-address-audit.md, using the
MySQL mapping in spec 23 §4 (types, generated-column unique keys, CHECK constraints,
triggers).
```

**What Claude builds:**

1. Migrations for `users`, `customers` (one row per phone, for both registered and guest
   customers), the Bangladesh address model, the permission catalogue, permission grants,
   and the append-only `audit_logs` table.
2. PHP backed enums in `app/Enums/` for every status and role value.
3. Eloquent models, factories and seeders (the permission catalogue seeder).
4. Tests: every unique key, every CHECK constraint, enum values match the database values,
   the audit log cannot be updated or deleted.

**Browser check:** none needed (no pages yet). Instead, run `php artisan migrate:fresh --seed`
on the dev database and show the list of tables.

---

## Step 3: The rest of the schema (all tables from spec 23 §4)

```text
Do Step 3 from docs/LARAVEL_BUILD_PROMPTS.md.

Follow all the Standing rules. Create the migrations for every remaining table in the
final schema, using spec 23 §4 and the legacy schema in backend/ as the reference. Only
the schema, models, enums and factories. No services, routes or pages yet.
```

**What Claude builds:**

1. Migrations for all the remaining tables: catalogue (products, variants, attributes,
   images, categories), cart and wishlist, coupons and coupon usage, shipping zones and
   rates, orders, order items, payments and payment screenshots, shipments and courier
   data, risk checks, CMS sections and campaigns, Meta pixels and events, report tables,
   customer sessions and one-time codes.
2. Money is `decimal(12,2)`. Times are UTC. Foreign keys, unique keys and indexes as the
   legacy schema has them. Partial unique indexes become generated columns plus unique
   keys (spec 23 §4.2).
3. The order-status trigger from spec 23 §4.4 (or the fallback, if Step 0 found that
   triggers are not allowed. Ask the user if this is unclear).
4. Models, enums and factories for every table.
5. Tests for every generated-column unique key and every CHECK constraint.

**Browser check:** none. Run `php artisan migrate:fresh --seed` and compare the table list
with the legacy schema. Report any table that is missing.

---

## Step 4: Data import tools (spec 23 §5)

```text
Do Step 4 from docs/LARAVEL_BUILD_PROMPTS.md.

Follow all the Standing rules. Build the legacy:import and legacy:verify artisan commands
from spec 23 §5. Do not touch the live Supabase data. Only read an export file.
```

**What Claude builds:**

1. The export instructions or script from spec 23 §5.2 (runs on this computer, reads only).
2. `php artisan legacy:import {path}`: imports the export into MySQL.
3. `php artisan legacy:verify {path}`: compares row counts, money totals and key fields.
4. Tests using a small fake export file.
5. A practice run: ask the user for a real Supabase export (or how to make one), import it
   into the **dev** database, and run verify. Report every mismatch.

**Browser check:** none. After the import, check that the Admin, Manager and Customer
accounts from `userid_password.md` exist in the dev database. If they don't, create them
as in Standing rule 6.

---

## Step 5: Admin login, RBAC and Manager accounts (spec 03)

```text
Do Step 5 from docs/LARAVEL_BUILD_PROMPTS.md.

Follow all the Standing rules. Build
.claude/implementation specs/03-admin-auth-rbac-manager-accounts.md in Laravel,
with spec 23 §6 for sessions and guards.
```

**What Claude builds:**

1. The system Admin seeder (safe to run more than once).
2. The `admin` session guard, back-office login and logout pages, and the session rules.
3. Permission gates and `can:` middleware that follow the matrix in `06-rbac.md` §5.18.
4. Manager management pages: create, edit, disable a Manager, and grant permissions,
   following all the hierarchy rules. Every action is written to the audit log.
5. Port the legacy `spec-02-admin-rbac` / `spec-06-rbac` / `spec-03-audit` tests.

**Browser check:** log in as Admin, create and edit a Manager, grant a permission. Log in as
`manager_test1` and `manager_test2`. Check that they see only what they are allowed to,
and that a direct URL to a forbidden page is refused. Check logout. Use only the passwords
in `userid_password.md`.

---

## Step 6: Rate limiting and security hardening (spec 04)

```text
Do Step 6 from docs/LARAVEL_BUILD_PROMPTS.md.

Follow all the Standing rules. Build
.claude/implementation specs/04-rate-limiting-and-security-hardening.md in Laravel,
using requirement 11-security-hardening.md and spec 23 §6.
```

**What Claude builds:**

1. Laravel `RateLimiter` limits on the database cache store for login, OTP, checkout,
   lookup and the other sensitive endpoints.
2. CSRF on every form, security headers, cookie settings, input sanitizing helpers, and the
   safe outbound-fetch helper.
3. Login lockout rules. Note: the local `.env` may turn lockout off for testing. Keep the
   code in place, and do not change the user's `.env` setting.
4. Port the legacy `spec-04-security` tests.

**Browser check:** the login form shows a clear message when the limit is reached (test
with a **made-up** user ID, never with a real account's wrong password). The response
headers are present. A form posted without the CSRF token is refused.

---

## Step 7: File storage and image uploads (spec 06)

```text
Do Step 7 from docs/LARAVEL_BUILD_PROMPTS.md.

Follow all the Standing rules. Build
.claude/implementation specs/06-file-storage-and-image-uploads.md in Laravel, with
the private and public disks from CLAUDE.md §2 and spec 23 §6.
```

**What Claude builds:**

1. The private disk (payment screenshots) and the public disk (product and CMS images),
   with `storage:link`.
2. Upload checks: file type, size, real content check, image re-encode, max 5 MB / 2000 px.
3. A protected route that serves private files only to users with the right permission.
4. Port the legacy `spec-22-storage` tests.

**Browser check:** as Admin, upload a test image and see it shown. Try a fake image
(a renamed text file) and see it refused. A private file URL refuses a logged-out visitor.

---

## Step 8: Customer accounts, login and profile (spec 08)

```text
Do Step 8 from docs/LARAVEL_BUILD_PROMPTS.md.

Follow all the Standing rules. Build
.claude/implementation specs/08-customer-accounts-auth-and-profile.md in Laravel,
with the customer guard from spec 23 §6. Checkout must never require an account.
```

**What Claude builds:**

1. The `customer` session guard (separate from `admin`).
2. Register, login, logout, profile edit, addresses, password change.
3. Password reset by email OTP, with the SMTP settings from `.env`. In tests, use the
   `array` mailer.
4. Port the legacy `spec-01-auth` tests.

**Browser check:** register a new test customer, log out, log in again, edit the profile,
add an address. Log in with the Customer account from `userid_password.md`. Check that a
customer cannot open any admin page. Check the password-reset pages (do not send email to
a real customer address).

---

## Step 9: Catalogue admin management (spec 05)

```text
Do Step 9 from docs/LARAVEL_BUILD_PROMPTS.md.

Follow all the Standing rules. Build
.claude/implementation specs/05-catalogue-schema-and-admin-management.md in Laravel
(the tables already exist from Step 3; add any that are missing).
```

**What Claude builds:**

1. Back-office pages to manage categories, products, variants (size, colour), attributes,
   stock and product images.
2. Permission checks on every page and every action. Audit log entries.
3. Port the legacy `spec-05-catalogue` tests.

**Browser check:** as Admin, create a category, then a product with two variants and an
image, then edit and hide it. As a Manager without the catalogue permission, check that you
are refused.

---

## Step 10: Storefront browsing, SEO and WhatsApp button (specs 07 and 19)

```text
Do Step 10 from docs/LARAVEL_BUILD_PROMPTS.md.

Follow all the Standing rules. Build
.claude/implementation specs/07-storefront-catalogue-browsing-and-seo.md and
.claude/implementation specs/19-whatsapp-click-to-chat.md in Laravel Blade, with
spec 23 §8 for SEO. Load the design, frontend and seo skills first.
```

**What Claude builds:**

1. Server-rendered storefront pages: home (simple version until Step 20), category pages,
   product listing with filters and sort, product detail page, and search.
2. SEO: the `<x-seo>` component, canonical URLs on frabrilike.com, Open Graph, JSON-LD,
   `sitemap.xml`, `robots.txt`, SEO-friendly URLs, the same URLs as the old site where possible.
3. The WhatsApp click-to-chat button with the canonical product URL.
4. Mobile-first, clean design (CLAUDE.md §8).
5. Port the matching legacy storefront tests.

**Browser check:** as a logged-out visitor, browse categories, filter, sort, search, open a
product page, click the WhatsApp button (check the link only, do not send a message). View
the page source and check the title, canonical URL, OG tags and JSON-LD. Check phone width.
Check `sitemap.xml` and `robots.txt`.

---

## Step 11: Cart and wishlist (spec 09)

```text
Do Step 11 from docs/LARAVEL_BUILD_PROMPTS.md.

Follow all the Standing rules. Build
.claude/implementation specs/09-cart-and-wishlist.md in Laravel. The server cart is the
only source of prices. Alpine.js only improves the interface.
```

**What Claude builds:**

1. The server-side cart for guests and logged-in customers, and merging the guest cart when
   the customer logs in.
2. The JSON endpoints for cart updates (`routes/api.php`), with CSRF and rate limits.
3. Stock checks, the wishlist, and the cart page and mini-cart.
4. Port the legacy `spec-09-cart-wishlist` tests.

**Browser check:** as a guest, add items, change quantity, remove an item, then log in as
the Customer from `userid_password.md` and check that the cart merged. Try to add more than
the stock. Add to and remove from the wishlist. Check that prices come from the server
(changing a price in the browser must not change the total).

---

## Step 12: Coupon engine and coupon admin (spec 10)

```text
Do Step 12 from docs/LARAVEL_BUILD_PROMPTS.md.

Follow all the Standing rules. Build
.claude/implementation specs/10-coupon-engine-and-admin-management.md in Laravel,
following requirement 10-coupon-discount.md exactly.
```

**What Claude builds:**

1. The coupon validation and discount service (all coupon types and limits in the
   requirement), with row locks so the last use of a coupon can't be used twice.
2. Back-office coupon pages and the coupon usage view.
3. Apply and remove a coupon on the cart page.
4. Port the legacy `spec-10-coupon` tests, including the concurrency tests.

**Browser check:** as Admin, create a percentage coupon and a fixed coupon with limits.
As a customer, apply each one, try an expired one, and try one below the minimum spend.
Check the money totals by hand.

---

## Step 13: Shipping fee (spec 21)

```text
Do Step 13 from docs/LARAVEL_BUILD_PROMPTS.md.

Follow all the Standing rules. Build
.claude/implementation specs/21-shipping-fee-computation.md in Laravel. It must be done
before checkout (Step 14).
```

**What Claude builds:**

1. Shipping zones and rates (district plus the metropolitan setting), and free-shipping limits.
2. The one shipping-fee service that every total uses.
3. Back-office pages to manage zones and rates.
4. Port the legacy `spec-21-shipping` tests.

**Browser check:** as Admin, set a rate for Dhaka city and for outside Dhaka, and a free
shipping limit. On the cart, change the address district and check that the fee changes
correctly.

---

## Step 14: Checkout and order creation (spec 11)

```text
Do Step 14 from docs/LARAVEL_BUILD_PROMPTS.md.

Follow all the Standing rules. Build
.claude/implementation specs/11-checkout-and-order-creation-transaction.md in Laravel,
following requirements 03-payment-order.md and 07-order-state-machine.md. This is
the highest-risk step. Prices, discounts, stock and totals are decided only on the server.
```

**What Claude builds:**

1. The checkout page for guests and customers (no account needed), with the Bangladesh
   address form.
2. Cash on delivery and bKash manual payment (transaction ID plus screenshot upload to the
   private disk).
3. The single order-creation transaction: stock locked and deducted once, coupon usage
   recorded once, totals computed on the server, no duplicate orders on double-click or
   resubmit.
4. The order confirmation page.
5. Port the legacy `spec-11-checkout` tests, including double-submit and concurrency tests.

**Browser check:** place a COD order as a guest. Place a bKash order as the Customer from
`userid_password.md`, with a test screenshot. Try double-clicking Place Order. Try an item
that has just run out of stock. Check in the dev database that stock dropped exactly once
and the totals are correct.

---

## Step 15: Order state machine (spec 12)

```text
Do Step 15 from docs/LARAVEL_BUILD_PROMPTS.md.

Follow all the Standing rules. Build
.claude/implementation specs/12-order-state-machine-service.md in Laravel.
07-order-state-machine.md §5.21 is the authority for every order, payment and shipment
state change.
```

**What Claude builds:**

1. The one state-machine service. It is the only code allowed to change order, payment and
   shipment status. It uses atomic `UPDATE ... WHERE status = ?` and row locks.
2. Every allowed change, a refusal for every change that is not allowed, and the side
   effects (stock back on cancel, coupon usage back, and so on).
3. The database trigger guard from Step 3 is checked.
4. Port the legacy `spec-07-order-state-machine` tests: every allowed change, every
   refused change, and the concurrency cases.

**Browser check:** not much UI yet. Use the orders from Step 14 and run the service through
tinker or a test command: confirm a bKash payment, cancel a COD order, and check that stock
came back. The full UI check is in Step 16.

---

## Step 16: Admin order panel and customer management (spec 13)

```text
Do Step 16 from docs/LARAVEL_BUILD_PROMPTS.md.

Follow all the Standing rules. Build
.claude/implementation specs/13-admin-order-panel-and-customer-management.md in Laravel.
Every status button calls the state-machine service from Step 15.
```

**What Claude builds:**

1. The back-office order list (filters, search, paging) and the order detail page.
2. Buttons only for the status changes allowed right now, checked again on the server.
   Payment screenshot viewer for bKash. Notes, and the audit history.
3. The customer list and customer detail page.
4. Port the legacy `spec-12-admin-order-panel` tests.

**Browser check:** as Admin, open an order, verify a bKash payment, confirm the order, move
it forward, and cancel another order. As `manager_test1` / `manager_test2`, check that only
the allowed actions work. Check that a forbidden status change sent directly is refused.

---

## Step 17: Courier integration: Pathao and Steadfast (spec 14)

```text
Do Step 17 from docs/LARAVEL_BUILD_PROMPTS.md.

Follow all the Standing rules. Build
.claude/implementation specs/14-courier-abstraction-and-shipment-creation.md in Laravel,
with spec 23 §7. Use the official Pathao and Steadfast API documentation. Do NOT create
a real parcel without asking me first.
```

**What Claude builds:**

1. The courier registry and one adapter contract, with `app/Services/Courier/PathaoClient.php`
   and `SteadfastClient.php` (Laravel HTTP client, with timeouts and token refresh).
2. Shipment creation with the `CREATING` lock, no duplicate parcels, retry and change-courier,
   link an existing parcel, and recovery of stuck shipments.
3. Back-office buttons on the order page, and the courier settings page (keys come from `.env`).
4. Port the legacy `spec-14-courier` tests with faked HTTP.

**Browser check:** on a confirmed order, open the Create Shipment screen and check that
everything up to the final send works. Only send a real parcel if the user says yes. Check
that a second click does not create a second parcel (with the HTTP fake, or in a test).

---

## Step 18: Status sync, Track Order, guest lookup, order history (spec 15)

```text
Do Step 18 from docs/LARAVEL_BUILD_PROMPTS.md.

Follow all the Standing rules. Build
.claude/implementation specs/15-status-sync-track-order-and-guest-lookup.md in Laravel.
Courier webhooks go in routes/api.php. Polling runs from the scheduler.
```

**What Claude builds:**

1. Courier webhook endpoints (token checked, safe to receive twice) and scheduled polling.
2. The public Track Order page, the guest order lookup by order number plus phone (rate
   limited, never reveals whether an order exists), and the customer's order history.
3. Port the legacy `spec-15-tracking` tests.

**Browser check:** as a guest, look up an order from Step 14 with its order number and
phone, then try a wrong phone. As the Customer, open order history and an order. Open Track
Order. Send a fake webhook request locally and check the status update.

---

## Step 19: Customer risk check (spec 16)

```text
Do Step 19 from docs/LARAVEL_BUILD_PROMPTS.md.

Follow all the Standing rules. Build
.claude/implementation specs/16-customer-risk-check.md in Laravel, following
requirement 09-fraud-risk-check.md. Use the official provider documentation.
```

**What Claude builds:**

1. The risk-check service: runs only when staff click it, cached per customer, fails safely,
   shows only the allowed fields, and never blocks or cancels an order by itself.
2. The Risk Check button and result panel on the admin order page.
3. Port the legacy `spec-16-risk-check` tests.

**Browser check:** as Admin, run a risk check on an order and see the result. Run it again
and check that the cached result is used. As a Manager without permission, check that it is refused.

---

## Step 20: Homepage CMS and campaigns (spec 17)

```text
Do Step 20 from docs/LARAVEL_BUILD_PROMPTS.md.

Follow all the Standing rules. Build
.claude/implementation specs/17-homepage-cms-and-campaigns.md in Laravel, following
requirement 13-homepage-cms.md.
```

**What Claude builds:**

1. Homepage sections and campaigns with start and end times checked on the server, and
   automatic or manual product choice.
2. The Homepage Builder in the back office, and a logged-in preview.
3. The real homepage replaces the simple one from Step 10.
4. Port the legacy `spec-13-homepage-cms` tests.

**Browser check:** as Admin, add a banner section and a product section, schedule a
campaign, preview it, then publish. As a visitor, check the homepage at desktop and phone
width. Check that an expired campaign is hidden.

---

## Step 21: Meta Pixel and Conversions API (spec 18)

```text
Do Step 21 from docs/LARAVEL_BUILD_PROMPTS.md.

Follow all the Standing rules. Build
.claude/implementation specs/18-meta-pixel-and-conversions-api.md in Laravel, including
the admin Meta Tracking page where the client adds their own pixel ID and CAPI token.
Use the official Meta documentation. Server events go through the database queue.
```

**What Claude builds:**

1. Browser pixel and server CAPI events with the same `event_id`, so Meta removes duplicates.
2. `Purchase` sent exactly once, when the order becomes `CONFIRMED`, with the discounted
   total. Customer data hashed. A Meta failure must never break an order.
3. The admin Meta Tracking page (several pixels, token stored safely, test event code).
4. Queued sending through the database queue and the scheduler.
5. Port the legacy `spec-08-analytics-meta` tests.

**Browser check:** as Admin, add the **test** pixel from `.env` (not the client's live pixel
unless the user says so). As a visitor, view a product, add to cart, check out, then confirm
the order as Admin. Check the browser network requests and the queued server events. Ask the
user to check Meta Events Manager with the test code.

---

## Step 22: Analytics and business reports (spec 20)

```text
Do Step 22 from docs/LARAVEL_BUILD_PROMPTS.md.

Follow all the Standing rules. Build
.claude/implementation specs/20-analytics-and-business-reports.md in Laravel. Business
days use Asia/Dhaka time. CSV export runs on the database queue.
```

**What Claude builds:**

1. All the report groups from `05-admin-operations.md` §5.9, with limits and paging, and
   one clear rule for when revenue counts.
2. The reports pages in the back office, and CSV export through the queue.
3. Port the legacy `spec-20-analytics-reports` tests.

**Browser check:** as Admin, open every report, change date ranges, and export a CSV and
open it. Check a few numbers by hand against the test orders. As a Manager without
permission, check that it is refused.

---

## Step 23: Scheduler, queue, backups and deployment setup (spec 23 §10)

```text
Do Step 23 from docs/LARAVEL_BUILD_PROMPTS.md.

Follow all the Standing rules. Set up everything in spec 23 §10 for the shared cPanel
host: the scheduler, the queue worker run from the scheduler, backups, and the
deployment guide.
```

**What Claude builds:**

1. Every scheduled task in `routes/console.php` (courier polling, Meta queue, report
   exports, clean-up), and `queue:work --stop-when-empty` from the scheduler.
2. Backup commands (database plus private files), with the retention from Step 0.
3. A written deployment guide in `docs/`: upload steps, `.env` on the server, the cron line
   (`php artisan schedule:run` every minute), `storage:link` (or the fallback), Vite build
   locally, file permissions, and Cloudflare / `TrustProxies`.
4. Update `docs/ADMIN_GUIDE.md` and `docs/MANAGER_GUIDE.md` (and the Bangla versions) if
   any screen changed.

**Browser check:** run `php artisan schedule:run` locally and check that queued jobs were
processed. Make a backup and restore it into a scratch database.

---

## Step 24: Full test pass and staging practice run (spec 23 §11 step 11)

```text
Do Step 24 from docs/LARAVEL_BUILD_PROMPTS.md.

Follow all the Standing rules. Run the complete check before going live: every test,
every acceptance item in spec 23, a full import practice run, and a complete browser
test of the whole site.
```

**What Claude does:**

1. Run the full Pest suite. Check that every legacy Vitest file has a Pest counterpart
   (spec 23 §9). List anything still missing.
2. Check every item in spec 23 "Acceptance criteria" and "Tests required", and report each one.
3. A fresh full import of the latest Supabase export, then `legacy:verify`.
4. A full browser test of the whole site with every role from `userid_password.md`:
   visitor, Customer, Admin, `manager_test1`, `manager_test2`. Browse, cart, coupon, checkout
   (COD and bKash), order panel, shipment screen, tracking, guest lookup, risk check,
   homepage CMS, Meta events, reports, and phone width.
5. Run the `security-review` and `code-review` skills on the Laravel code, and fix the real
   problems (commit and push each fix).
6. A written go-live checklist for the user.

---

## Step 25: Go live and remove the old code (spec 23 §5.5 and §11 step 12)

**Only do this after the owner signs off on Step 24.**

```text
Do Step 25 from docs/LARAVEL_BUILD_PROMPTS.md.

Follow all the Standing rules. The owner has approved go-live. Walk me through the
cut-over in spec 23 §5.5 one action at a time, and ask me before every action on the
live server or the live data.
```

**What Claude does:**

1. Walk the user through the cut-over: final export, import on the server, verify, switch
   the domain, smoke test the live site. Ask before every live action.
2. Keep the rollback plan ready until the user confirms the live site works.
3. After the user confirms, in a separate commit: delete `backend/`, `frontend/`, `shared/`,
   the root `package.json` workspace and the old CI config, and move any still-useful docs.
   Update `CLAUDE.md` so it no longer mentions the legacy folders.

---

## If something goes wrong

Paste one of these to Claude:

- **A test fails or the site shows an error:**
  `Step N is not finished: <describe what you saw>. Find the cause, fix it, re-run all tests and the browser check, then commit and push. Follow the Standing rules in docs/LARAVEL_BUILD_PROMPTS.md.`
- **Claude stopped in the middle of a step (new session):**
  `Continue Step N from docs/LARAVEL_BUILD_PROMPTS.md. First check git log and git status to see what is already done, then finish the rest. Follow the Standing rules.`
- **You want to check a step again:**
  `Re-check Step N from docs/LARAVEL_BUILD_PROMPTS.md: run its tests and the full suite, and do its browser check again. Report the results. Do not change code unless something is broken.`

---

## Progress checklist

Claude ticks a step here (and commits and pushes) only when the step report says all tests
pass, the browser check passed, and everything is pushed.

- [ ] Step 0: Decisions and host check (owner)
- [x] Step 1: Laravel skeleton and foundation (spec 01) — 48 tests pass, browser check passed, pushed (bdccb36)
- [x] Step 2: Core schema (spec 02) — 243 tests pass, migrate:fresh --seed checked on dev DB, pushed (0436719)
- [x] Step 3: The rest of the schema (spec 23 §4) — 456 tests pass, migrate:fresh --seed checked on dev DB (49 app tables, legacy parity), pushed (92ad4ad)
- [ ] Step 4: Data import tools (spec 23 §5)
- [x] Step 5: Admin login, RBAC, Manager accounts (spec 03) — 689 tests pass, browser check passed (phone-width not measurable in this browser), pushed (5917e37)
- [x] Step 6: Rate limiting and security (spec 04) — 779 tests pass, browser check passed, pushed
- [x] Step 7: File storage and uploads (spec 06) — 861 tests pass, browser check passed, pushed (9c769f3)
- [x] Step 8: Customer accounts (spec 08)
- [x] Step 9: Catalogue admin (spec 05)
- [x] Step 10: Storefront, SEO, WhatsApp (specs 07, 19)
- [x] Step 11: Cart and wishlist (spec 09)
- [x] Step 12: Coupons (spec 10)
- [x] Step 13: Shipping fee (spec 21)
- [x] Step 14: Checkout and order creation (spec 11)
- [x] Step 15: Order state machine (spec 12)
- [x] Step 16: Admin order panel (spec 13)
- [x] Step 17: Courier: Pathao, Steadfast (spec 14)
- [x] Step 18: Tracking and guest lookup (spec 15)
- [x] Step 19: Risk check (spec 16)
- [x] Step 20: Homepage CMS (spec 17) — 1932 tests pass, browser check passed, pushed
- [x] Step 21: Meta Pixel and CAPI (spec 18)
- [x] Step 22: Reports (spec 20)
- [x] Step 23: Scheduler, backups, deployment (spec 23 §10)
- [x] Step 24: Full test pass and staging practice run - owner signed off 2026-12-01 with the open items below accepted. Full suite 2358 passed, 0 failed (2026-12-01). Import + legacy:verify green; code review fixes done; browser checks done for Admin, manager_test1, manager_test2 (403 on Managers, Reports, Shipping, Meta Tracking, menu hides them), Customer 1 and visitor flows, homepage builder, campaigns, coupons, reports + CSV download, shipping, Meta Tracking (fake token masked, removed), couriers; migrate:fresh --seed and the 197 spec-23 tests pass on MySQL 8.4.9 and MariaDB 10.6.21 (5 migrations fixed for MariaDB); backup restore verified; old-page head tags aligned with the Next.js pages; logo and footer links 44px on phones; Pixel error beacon decision documented. STILL OPEN (local, not verified): Customers 2 and 3 do not exist in the local database; manager confirm/reject payment was not clicked (no order was waiting; Pest only); the 390px render could not be measured (window would not resize; checked from CSS and a test); old Next.js site not run side by side (source comparison only). Cannot be done locally: cut-over import verify, backup on the real host, real Meta send, real courier parcel. Details in docs/GO_LIVE_CHECKLIST.md and docs/LEGACY_TEST_MAPPING.md.
- [ ] Step 25: Go live and remove the old code
