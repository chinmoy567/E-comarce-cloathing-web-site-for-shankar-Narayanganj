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

## Rules

- Tests use the MySQL database `frabrilike_test` (`.env.testing`, forced in `phpunit.xml`).
  `tests/TestCase.php` refuses any database whose name does not end in `_test`.
- Files that touch the database add `uses(RefreshDatabase::class)`. Migration and
  concurrency tests must not, because DDL and second connections break its transaction.
- Outbound HTTP is blocked (`Http::preventStrayRequests()`); fake providers with `Http::fake()`.
- Shared fixtures live in `<folder>/Fixtures/` (not executed: names do not end in `Test.php`).
