# Test organization

Pest tests, organized by spec (CLAUDE.md §10). Each folder is a `<testsuite>` in
`phpunit.xml`; run one with `php artisan test --testsuite=<name>`.

| Folder | Suite | Covers |
| --- | --- | --- |
| `shared/` | `shared` | Foundation (spec 01): migrations, health endpoint, error envelope and hygiene, strict Form Requests, pagination, body limit, CORS, CSRF, security headers, log redaction, layouts. Spec 02: enum parity, CustomerService (+ concurrency), UserService, transactions. Step 3: geography schema and seed |
| `spec-01-auth/` | `spec01` | Spec 02 identity constraints (raw SQL: role CHECK, role shape, phone uniques and format, single system admin, address discriminators) and the phone normalizer |
| `spec-03-audit/` | `spec03` | Spec 02 append-only audit log (AuditLogger, AuditLog model, securityEvents scope) |
| `spec-05-catalogue/` | `spec05` | Spec 05 catalogue constraints (stock never negative, no stored OUT_OF_STOCK, compare-at price, category and attribute delete guards) |
| `spec-06-rbac/` | `spec06` | Spec 02 permission catalogue seed (§5.18 matrix) and PermissionService grants (+ concurrency) |
| `spec-07-order-state-machine/` | `spec07` | Spec 12 status-write guard triggers (raw status writes refused outside the transition context) |
| `spec-13-homepage-cms/` | `spec13` | Spec 17 section_type immutability (model guard) |
| `spec-23-conversion/` | `spec23` | Spec 23 §4 schema mapping: schema snapshot parity, generated-column uniques, status_sequence, CHECK constraints, reference seeds. Step 4: `legacy:import` and `legacy:verify` (`LegacyImportTest`, `LegacyVerifyTest`, fake export built by `Fixtures/ExportFixture.php`) |

Folder names follow the legacy Vitest folder a test ports from (docs/LARAVEL_BUILD_PROMPTS.md
standing rule 4), so RBAC lives in `spec-06-rbac/`, not a new `spec-02-*` name. Create each new
folder when its first test is written, register it in `phpunit.xml`, and add a row above.
The old Vitest suites in `../backend/tests/` are the checklist of cases to port.

## Legacy Vitest files ported (spec 23 §9 checklist)

| Legacy file (`backend/tests/`) | Pest counterpart | Notes |
| --- | --- | --- |
| `shared/app.test.ts` | `shared/HealthEndpointTest`, `SecurityHeadersTest`, `NoCorsTest`, `BodyLimitTest`, `StrictInputTest`, `ExceptionHygieneTest` | The "allowlisted origin" case is dropped: the Laravel app is same-origin only (spec 01), so no origin is allowed. |
| `shared/env.test.ts` | `shared/RequiredConfigTest` | The wildcard-CORS case is not applicable (no CORS allowlist exists). |
| `shared/health.repository.test.ts` | `shared/HealthServiceTest` | |
| `shared/migrate.test.ts` | `shared/MigrationsTest` | |
| `shared/pagination.test.ts` | `shared/PaginationTest` | Supabase range-bound conversion is replaced by Laravel's paginator. |

| `shared/customers.repository.test.ts` | `shared/CustomerServiceTest`, `shared/CustomerConcurrencyTest` | The concurrency case uses real separate processes (`tests/Support/race.php`). |
| `shared/users.repository.test.ts` | `shared/UserServiceTest` | Passing `role` / `customer_id` / `is_system_admin` to update now throws instead of being silently ignored. |
| `shared/enums.parity.test.ts` | `shared/EnumParityTest` | Reads the MySQL CHECK clauses instead of `pg_enum`. Covers the spec 02 value sets; later specs add rows. |
| `shared/transaction.test.ts` | `shared/TransactionTest` | |
| `spec-01-auth/schema.identity.test.ts` | `spec-01-auth/IdentitySchemaTest` | Adds lower-case value cases (the MySQL collation is case-insensitive). |
| `spec-01-auth/phone.test.ts` | `spec-01-auth/PhoneTest` | |
| `spec-03-audit/audit.repository.test.ts` | `spec-03-audit/AuditLoggerTest` | `listAll` (the admin audit list) is spec 03 and not built yet. |
| `spec-06-rbac/permissions.seed.test.ts` | `spec-06-rbac/PermissionSeedTest` | |
| `spec-06-rbac/permissions.repository.test.ts` | `spec-06-rbac/PermissionServiceTest`, `spec-06-rbac/PermissionGrantConcurrencyTest` | |
| `spec-05-catalogue/catalogue.schema.test.ts` | `spec-05-catalogue/CatalogueSchemaTest` | The second-primary-image case is in `spec-23-conversion/GeneratedColumnUniquesTest`. |
| `shared/geography.repository.test.ts` (cases 6 to 10) | `shared/GeographySchemaTest` | The read functions (cases 1 to 5) come with `GeographyService`. |
| `spec-13-homepage-cms/homepageSections.sectionTypeImmutable.test.ts` (schema part) | `spec-13-homepage-cms/SectionTypeImmutableTest` | The trigger is replaced by the model guard; the API part comes with the CMS admin (step 20). |

Not yet ported (later steps): `geography.api` and geography reads (with `GeographyService`), `safeFetch` (step 6),
`courierLocationMapping` (step 17), `resetAdminPassword.script` (step 5), and every case in
`spec-01-auth`, `spec-03-audit` and `spec-06-rbac` that needs login, routes or permission
enforcement (step 5).

## Rules

- Tests use the MySQL database `frabrilike_test` (`.env.testing`, forced in `phpunit.xml`).
  `tests/TestCase.php` refuses any database whose name does not end in `_test`.
- Files that touch the database add `uses(RefreshDatabase::class)`. Migration and
  concurrency tests must not, because DDL and second connections break its transaction.
- Outbound HTTP is blocked (`Http::preventStrayRequests()`); fake providers with `Http::fake()`.
- Shared fixtures live in `<folder>/Fixtures/` (not executed: names do not end in `Test.php`).
- Helpers live in `tests/Support/`: `RawSql` (raw constraint inserts, and `assertRejected`
  checking the MySQL error code and constraint name) and `race()` (closures in parallel
  processes). Race closures must be one per line and must not use `$this`.
