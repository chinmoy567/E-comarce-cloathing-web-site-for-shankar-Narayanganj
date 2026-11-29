# Test organization

Pest tests, organized by spec (CLAUDE.md §10). Each folder is a `<testsuite>` in
`phpunit.xml`; run one with `php artisan test --testsuite=<name>`.

| Folder | Suite | Covers |
| --- | --- | --- |
| `shared/` | `shared` | Foundation (spec 01): migrations, health endpoint, error envelope and hygiene, strict Form Requests, pagination, body limit, CORS, CSRF, security headers, log redaction, layouts |

Planned folders (create each one when its first test is written, register it in
`phpunit.xml`, and add a row above): `spec-01-auth`, `spec-02-admin-rbac`, `spec-03-audit`,
`spec-04-security`, `spec-05-catalogue`, … `spec-22-storage`, `spec-23-conversion`.
The old Vitest suites in `../backend/tests/` are the checklist of cases to port.

## Legacy Vitest files ported (spec 23 §9 checklist)

| Legacy file (`backend/tests/`) | Pest counterpart | Notes |
| --- | --- | --- |
| `shared/app.test.ts` | `shared/HealthEndpointTest`, `SecurityHeadersTest`, `NoCorsTest`, `BodyLimitTest`, `StrictInputTest`, `ExceptionHygieneTest` | The "allowlisted origin" case is dropped: the Laravel app is same-origin only (spec 01), so no origin is allowed. |
| `shared/env.test.ts` | `shared/RequiredConfigTest` | The wildcard-CORS case is not applicable (no CORS allowlist exists). |
| `shared/health.repository.test.ts` | `shared/HealthServiceTest` | |
| `shared/migrate.test.ts` | `shared/MigrationsTest` | |
| `shared/pagination.test.ts` | `shared/PaginationTest` | Supabase range-bound conversion is replaced by Laravel's paginator. |

Not yet ported (later steps): `shared/customers.repository`, `users.repository`, `enums.parity`,
`transaction` (step 2/3), `geography.*` (step 2/3), `safeFetch` (step 6),
`courierLocationMapping` (step 17), `resetAdminPassword.script` (step 5).

## Rules

- Tests use the MySQL database `frabrilike_test` (`.env.testing`, forced in `phpunit.xml`).
  `tests/TestCase.php` refuses any database whose name does not end in `_test`.
- Files that touch the database add `uses(RefreshDatabase::class)`. Migration and
  concurrency tests must not, because DDL and second connections break its transaction.
- Outbound HTTP is blocked (`Http::preventStrayRequests()`); fake providers with `Http::fake()`.
- Shared fixtures live in `<folder>/Fixtures/` (not executed: names do not end in `Test.php`).
