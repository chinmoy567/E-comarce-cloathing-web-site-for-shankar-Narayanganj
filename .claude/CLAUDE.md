# CLAUDE.md

## Project Rules

This is a Bangladesh-focused e-commerce platform.

Before implementing or modifying anything, **read the relevant files inside `.claude/project requirment documents/` first**.

```text
.claude/project requirment documents/
├── 01-overview.md
├── 02-customer.md
├── 03-payment-order.md
├── 04-courier-shipment.md
├── 05-admin-operations.md
├── 06-rbac.md
├── 07-order-state-machine.md
├── 08-analytics-meta.md
├── 09-fraud-risk-check.md
├── 10-coupon-discount.md
├── 11-security-hardening.md
├── 12-whatsapp-contact.md
└── 13-homepage-cms.md
```

---

## 0. Website Identity

| Field | Value |
| --- | --- |
| Website / Brand Name | **Frabrilike** |
| Domain Name | **frabrilike.com** |
| Primary Website URL | **https://frabrilike.com** |

Use **Frabrilike** as the brand name and **frabrilike.com** as the canonical domain
everywhere: branding, page titles, SEO/Open Graph/Twitter metadata, canonical URLs,
sitemap, robots, JSON-LD, email templates, the footer, and configuration.

Never use a placeholder such as "Fashion Store", "Clothing Store", "E-commerce Platform",
or any other brand name in customer-facing output.

Read the identity from the shared config rather than re-typing it:
`config/site.php` (brand name, domain, canonical URL, contact defaults), read with
`config('site.*')` in PHP and Blade, plus `APP_URL` in `.env` for the absolute base URL.
Full definition: `01-overview.md` §1.0.

> **Paths.** The Laravel application lives in `laravel/` in this repository. Every
> Laravel path in these docs (`app/`, `config/`, `routes/`, `resources/`, `database/`,
> `tests/`) is relative to that folder. The legacy `backend/`, `frontend/` and `shared/`
> folders (the old Express / Next.js code) stay as a read-only reference until the
> conversion in `.claude/implementation specs/23-laravel-mysql-conversion.md` is finished
> and verified. Then they are deleted.

---

## 1. Source of Truth

Priority:

1. Current user instruction
2. Requirement files
3. Existing project architecture
4. Existing implementation
5. General best practices

Do not invent requirements.

If requirements conflict, identify the conflict before making a major change.

`07-order-state-machine.md` is authoritative for order, payment, and shipment state transitions.

---

## 2. Fixed Tech Stack

### Frontend

- Laravel Blade templates (server-rendered, for SEO)
- Tailwind CSS
- Alpine.js (small interactive pieces only)
- Vite, run **locally only** to build CSS/JS; the compiled files in `public/build/` are
  deployed. No Node runs on the server.

### Backend

- PHP 8.3
- Laravel 12
- Web routes (Blade pages, session auth) plus JSON endpoints in `routes/api.php` only
  where a page or an outside service needs them (cart updates, courier webhooks, Meta events)

### Database

- MySQL 8 (MariaDB 10.6+ compatible), InnoDB, `utf8mb4` / `utf8mb4_unicode_ci`

### Storage

- Laravel filesystem on the server: a **private** disk (`storage/app/private`) for payment
  screenshots and other sensitive files, and the **public** disk (`storage/app/public`,
  linked to `public/storage`) for product and CMS images

### Hosting

- One shared cPanel plan in Bangladesh: PHP, MySQL, SSH and cron
- No long-running processes, no Redis, no supervisor, no Node at runtime
- Queues use the `database` driver. Scheduled work runs from one cron entry
  (`php artisan schedule:run` every minute), and the scheduler drains queued jobs with
  `queue:work --stop-when-empty`
- Cache, sessions and rate-limit counters use the `database` driver (or `file`)

### Tests

- Pest (on PHPUnit) against a separate MySQL test database

Do not introduce another database, backend framework, or major technology unless explicitly required.

---

## 3. Architecture

```text
Browser
   ↓  HTML pages (Blade + Tailwind + Alpine.js), forms, a few JSON calls
Laravel 12
   routes → middleware → controllers → Form Requests → services → Eloquent models
   ↓
MySQL 8 (InnoDB, utf8mb4)
   ↓
Laravel filesystem (private disk + public disk)

cron (every minute) → php artisan schedule:run → scheduled commands + database-queue jobs
```

All of this runs on one shared cPanel host.

The **Laravel application is the business-logic authority**. Blade views render what the
server decided. Alpine.js only improves the interface and never decides prices,
permissions or state.

The frontend must never be trusted for:

- Authentication
- Authorization
- Prices
- Discounts
- Inventory
- Payment verification
- Order state
- Permissions
- Security-sensitive operations

Database credentials, `APP_KEY`, courier/Meta/risk-provider keys and SMTP passwords stay
in `.env` on the server. They never appear in Blade output, JavaScript, or the compiled
Vite assets.

---

## 4. Security

Always:

- Hash passwords securely (Laravel `Hash`: bcrypt or argon2id).
- Never store plaintext passwords.
- Keep secrets in environment variables (`.env`, read through `config/*.php`; never call
  `env()` outside config files).
- Enforce RBAC on the server (middleware, policies and gates), never only by hiding
  things in Blade.
- Validate all input server-side (Form Requests).
- Use parameterized database queries (Eloquent / query-builder bindings; no SQL built
  from strings).
- Keep CSRF protection on for every web form and state-changing request.
- Escape output in Blade (`{{ }}`). Use `{!! !!}` only for HTML that was sanitized on the server.
- Rate-limit sensitive endpoints (Laravel `RateLimiter` on the database cache store).
- Protect file uploads (type, size and content checks; private disk for sensitive files).
- Do not expose secrets or sensitive data in logs.
- Do not hard-code credentials.
- Do not trust client-provided prices or totals.

---

## 5. Business-Critical Rules

Follow the documented requirements for:

- Customer authentication/profile
- bKash manual payment
- COD
- Order state machine
- Inventory
- Courier integration
- RBAC
- Coupons
- Fraud/risk checks
- Meta Pixel/CAPI
- WhatsApp
- Homepage/Campaign CMS
- SEO

Do not create alternative implementations when the requirements already define the behavior.

---

## 6. External APIs

Never guess an external API.

Use the current official documentation for:

- Pathao
- Steadfast
- Meta
- Risk/fraud providers
- Other external services

Keep external integrations isolated in service classes under `app/Services/`
(for example `app/Services/Courier/PathaoClient.php`). They call out through Laravel's
HTTP client with explicit timeouts.

Handle API failures safely without corrupting internal order state.

---

## 7. Database

Use Laravel migrations (`database/migrations/`) for every schema change. Never edit the
live schema by hand.

MySQL rules:

- InnoDB tables, `utf8mb4` charset.
- Money as `decimal(12,2)`, never float.
- Timestamps stored in UTC (`APP_TIMEZONE=UTC`). Convert to Asia/Dhaka only for display
  and for business-day reporting.
- Status values stored as strings and validated by PHP backed enums in `app/Enums/`.
- MySQL has no partial unique indexes. Use a generated column plus a unique key, or a
  nullable unique column, as described in spec 23.

Maintain:

- Foreign keys
- Unique constraints
- Appropriate indexes
- Transactions (`DB::transaction()`)
- Row locks where needed (`lockForUpdate()`) and atomic conditional updates
  (`UPDATE ... WHERE status = ?`)

Prevent duplicate orders, double inventory deductions, duplicate shipments, and duplicate payment/event processing.

---

## 8. Frontend

The website must be:

- Mobile-first
- Responsive
- English
- Professional
- E-commerce focused

Avoid unnecessary AI-style visual design, excessive gradients, decorative effects, and unnecessary animations.

Prioritize usability, accessibility, performance, and product discovery.

---

## 9. Development Rules

Before changing code:

1. Read the relevant requirements.
2. Inspect the existing implementation.
3. Understand dependencies.
4. Make the smallest appropriate change.
5. Test the affected functionality.
6. Verify that existing features were not broken.
7. Commit and push that change immediately (§12, mandatory).

Do not rewrite working systems unnecessarily.

Do not add speculative features.

Do not introduce unnecessary technologies.

---

## 10. Test Organization (Spec-Wise)

Tests are Pest tests run against a separate MySQL test database (set in `.env.testing`,
never the live database). **All test files must be organized by spec in `tests/`**
(inside `laravel/`).

### Directory Structure

```
tests/
├── Pest.php               # Pest bootstrap (TestCase + RefreshDatabase)
├── TestCase.php
├── spec-01-auth/          # Customer auth & identity tests
├── spec-02-admin-rbac/    # Admin operations & RBAC tests
├── spec-03-audit/         # Audit logging tests
├── spec-04-security/      # Security hardening tests
├── spec-05-catalogue/     # Catalogue & admin management tests
├── spec-06-**/            # [Future specs, follow same pattern]
└── shared/                # Foundation tests (utilities, migrations, enums, etc.)
```

### When Adding a New Test File

1. **Identify which spec it belongs to** — Check `.claude/project requirement documents/` or the feature being tested.
2. **Save in the correct folder**:
   - If testing a new spec → Create `spec-XX-name/` and save there
   - If testing spec 01-05 → Save in the corresponding existing folder
   - If testing shared infrastructure (migrations, enums, transactions) → Save in `shared/`
3. **Register a new spec folder as a test suite in `phpunit.xml`**:
   - Add `<testsuite name="specXX"><directory>tests/spec-XX-name</directory></testsuite>`
4. **Document in `tests/TEST_ORGANIZATION.md`** if creating a new spec folder

### Example: Adding a test for Spec 06

```
tests/spec-06-shipment/OrderShipmentTest.php
```

Then add to `phpunit.xml` (once per spec folder):
```xml
<testsuite name="spec06">
    <directory>tests/spec-06-shipment</directory>
</testsuite>
```

### Why This Matters

- Clear relationship between tests and features
- Can run spec-specific tests with `php artisan test --testsuite=spec06`
  (or `./vendor/bin/pest --testsuite=spec06`)
- Easier to maintain and understand test coverage
- Aligns with `.claude/project requirement documents/` structure

---

## 11. Login Credentials for Web Testing

Whenever you test anything in the web app (browser testing, manual API login,
end-to-end checks, or any flow that needs a signed-in user), take the login
credentials from **`userid_password.md`** in the project root.

That file holds the user IDs and passwords for every test role:

- **Admin**
- **Manager** (`manager_test1`, `manager_test2`)
- **Customer** accounts

Rules:

1. **Always read `userid_password.md` first** before logging in as any role.
2. **Use only the user ID and password written in that file** for the role you are testing.
3. **Never guess, invent, or try alternative passwords.** Do not reuse passwords from
   memory, old notes, seed scripts, or other files when this file covers the role.
4. If login fails because of **rate limiting / lockout** (HTTP 429, "too many attempts"),
   **do not wait it out**. Clear the limiter state (`php artisan cache:clear`; the
   counters live in the `database` cache store, so a restart alone does not reset them),
   restart the dev server and every related process, then log in again with the
   credentials from `userid_password.md`. Do this autonomously; no need to ask.
   If login fails for any other reason (wrong password, account missing), **stop and
   tell the user**. Never retry with guessed passwords, and do not reset or change any
   account password unless the user asks.
5. If the role you need is not in the file, **ask the user** for the credentials.
6. **Never print the passwords** in chat output, commits, logs, test fixtures, or
   any other file. Refer to them only by role or user ID.

---

## 12. Commit and Push After Every Change (MANDATORY)

This rule is **mandatory and has no exceptions**. It applies to the main session and to
every subagent (backend-builder, frontend-builder, testing-agent, courier-integration,
security-agent, reviewers), every skill, and every implementation spec or plan.

After **every single small change** is complete and verified, commit it and push it
to GitHub immediately. Do not batch several unrelated changes into one commit, and do
not leave finished work uncommitted or unpushed.

Rules:

1. Make one small, focused commit per change, with a clear message
   (e.g. `feat(meta): add Meta Tracking admin page`, `fix(cart): ...`, `docs: ...`).
2. Run the relevant tests/checks before committing. Do not commit or push broken code.
3. Push to the GitHub remote right after each commit.
4. Never commit secrets: `.env` files, API keys, tokens, or credential files.
   Check `git status` / the staged diff before every commit.
5. Never force-push, rewrite history, or skip hooks (`--no-verify`) unless the user
   explicitly asks.
6. If a commit or push fails (hook failure, conflict, auth error), stop, fix the cause
   or report it to the user. Do not work around it silently.
7. Stage only the files you changed, by explicit path. Never `git add -A` / `git add .`
   (other sessions or agents may have unrelated work in the tree).
8. A change is not "done" until it is committed **and** pushed. Report the commit hash.

---

## 13. Final Priority

Always prioritize:

**Correctness → Security → Requirement Compliance → Data Integrity → Maintainability → Performance → Developer Convenience**

The requirement files contain the detailed behavior.

`CLAUDE.md` contains the rules Claude must follow while implementing them.
