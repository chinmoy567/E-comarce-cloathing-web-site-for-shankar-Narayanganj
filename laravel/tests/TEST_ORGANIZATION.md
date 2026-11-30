# Test organization

Pest tests, organized by spec (CLAUDE.md §10). Each folder is a `<testsuite>` in
`phpunit.xml`; run one with `php artisan test --testsuite=<name>`.

| Folder | Suite | Covers |
| --- | --- | --- |
| `shared/` | `shared` | Foundation (spec 01): migrations, health endpoint, error envelope and hygiene, strict Form Requests, pagination, body limit, CORS, CSRF, security headers, log redaction, layouts. Spec 02: enum parity, CustomerService (+ concurrency), UserService, transactions. Step 3: geography schema and seed |
| `spec-01-auth/` | `spec01` | Spec 02 identity constraints (raw SQL: role CHECK, role shape, phone uniques and format, single system admin, address discriminators) and the phone normalizer. Step 8 (spec 08): customer register/login/guard separation/rate limits (`CustomerAuthTest`), email OTP recovery and email change (`PasswordRecoveryTest`), guest claim by Order Number (`GuestClaimTest`), profile completeness and address (`ProfileTest`), phone change (`PhoneChangeTest`). Ports the `spec-01-auth/customerRecovery` and `customerVerification` cases |
| `spec-03-audit/` | `spec03` | Spec 02 append-only audit log (AuditLogger, AuditLog model, securityEvents scope). Step 5: the `/admin/audit-logs` page (`AuditLogPageTest`) |
| `spec-04-security/` | `spec04` | Step 6 (spec 04): named rate limiters and back-off (`RateLimitTest`), `UploadValidator`, `HtmlSanitizer`, `SafeHttp`, `StorefrontOrHttpsUrl` rule, pagination registry, HTTPS/headers baseline |
| `spec-05-catalogue/` | `spec05` | Spec 05 catalogue constraints (stock never negative, no stored OUT_OF_STOCK, compare-at price, category and attribute delete guards) |
| `spec-06-rbac/` | `spec06` | Spec 02 permission catalogue seed (§5.18 matrix) and PermissionService grants (+ concurrency). Step 5 (spec 03): the matrix through real gates (`RbacMatrixTest`), `ManagerServiceTest`, Manager pages over HTTP (`ManagerPagesTest`), back-office login, guards, sessions (`AdminAuthTest`) |
| `spec-07-storefront/` | `spec07storefront` | Step 10 (spec 07): visibility scope, hidden = 404, derived stock, filters/sort/pagination, search safety, customer-safe projection, slug redirects, product page, shared card, public ceiling, cache headers (`StorefrontBrowsingTest`); per-entity metadata, JSON-LD, canonical, sitemap, robots (`StorefrontSeoTest`). No legacy folder: the old storefront was Next.js |
| `spec-09-cart-wishlist/` | `spec09` | Step 11 (spec 09): `CartOperationsTest` (cookie/token hash, catalogue-only prices, decimal-safe totals, price precedence, quantity bounds in API and database, one line per variant, out-of-stock reserves nothing, hidden = 404, `resolveCartForPricing` parity, cart page, no-JS form posts); `CartMergeTest` (merge on login/registration, atomic, one active cart per customer, owner rule); `WishlistTest`; `CartSecurityTest` (no PII/price columns, hashed token, `carts:prune`); `CartConcurrencyTest` (double add, first-cart race; real processes, no RefreshDatabase). Ported from `backend/tests/spec-09-cart-wishlist` |
| `spec-10-coupon/` | `spec10` | Step 12 (spec 10): `CouponEngineTest` (the seven ordered checks, §8.22 messages, percentage/fixed/cap/rounding, minimum order, customer eligibility, per-customer limits, normalisation, derived status); `CouponUsageTest` (`recordCouponUsage`, one usage per order, the unique normalized code, the fixed-amount CHECK, ON DELETE RESTRICT); `CouponValidateEndpointTest` (public preview, byte-identical non-enumeration, client economics rejected, 429, cart-page apply/remove/replace/re-price); `CouponAdminTest` (permission matrix incl. Assigned rows, create/update rules, status, delete vs archive, list filters, usage view, audit rows, no product/category control); `CouponConcurrencyTest` (last-use race, per-customer race; real processes, no RefreshDatabase). Ported from `backend/tests/spec-10-coupon` |
| `spec-11-checkout/` | `spec11` | Step 14 (spec 11): `OrderCreationTest` (initial status triple and history per method, snapshots and cart conversion, the total CHECK, no client money or status field, prices re-read at placement, empty/out-of-stock cart, the §2.9.3 guest validation order, customer create-or-reuse with no login, registered saved-address and profile-completeness gate, idempotency replay / reuse / in-flight, coupon revalidation at placement and snapshot immutability, atomicity at the line insert and the coupon redemption, the checkout and confirmation pages); `PaymentSubmissionTest` (Transaction ID normalisation and global uniqueness at the API and the database, private-disk screenshot, replace and compensating delete, not-an-image refusal, order+phone non-enumeration, COD and non-submittable refusals, the per-order limiter); `OrderConcurrencyTest` (one order for one key, one order per cart, the last coupon redemption; real processes, no RefreshDatabase). Ported from `backend/tests/spec-11-checkout`. The payment resubmission loop (acceptance 25, test 18) is in `PaymentSubmissionTest` and runs through the Step 15 state machine |
| `spec-12-admin-order-panel/` | `spec12` | Step 16 (spec 13): every panel action as one transition with the other two statuses untouched, bKash confirm precondition, rejection metadata and no cascade, method mismatch, stock and coupon side effects, reasons, double click, COD collection resolution, permission matrix and direct-call refusal, audit rows (`OrderActionsTest`); list filters/tabs/sort/stale/discrepancy/pagination, detail, order-information whitelist and edit lock, dashboard counters (`OrderListAndDetailTest`); customer list, history across guest and registered, payment fields gated by `payment.view`, contact correction (`CustomerManagementTest`) |
| `spec-14-courier/` | `spec14` | Step 17 (spec 14): `ShipmentCreationTest` (create COD/bKash with the discounted amounts, readiness gates, the CREATING lock answered 409 while a call is in flight and the courier called once, failure never cascades and is never retried automatically, retry and change-courier from CREATION_FAILED only, the unknown-outcome guard `PARCEL_MAY_EXIST`, reference lookup before a retry, link-existing-parcel, recovery of stuck CREATING rows, mark-shipped, permission split `courier.select` / `courier.manage` / `shipment.*`, the ShipmentView contract, audit); `CourierAdapterTest` (Pathao and Steadfast on `Http::fake`: documented bodies, token cache / refresh / single-flight, local refusals, outcome NOT_CREATED vs UNKNOWN, status normalisation, no raw provider data, SafeHttp guard); `CourierServiceAndConfigTest` (the Cancel Shipment port, call audit without PII, courier settings, the order-panel section, credentials never in views or built assets). Ported from `backend/tests/spec-14-courier`. A scriptable `FakeCourierAdapter` is a third registry entry, which is itself the data-driven-registry proof. The legacy webhook and sync cases belong to Step 18 (spec 15) |
| `spec-21-shipping/` | `spec21` | Step 13 (spec 21): `ShippingCalculatorTest` (zone resolution, the three strategies and the exact threshold boundary, rate history, determinism, the unmatched tally, schema CHECKs and the single default zone); `ShippingEndpointsTest` (public quote, checkout preview: discount before shipping, minimum order excludes shipping, threshold on the post-discount subtotal, client money fields rejected, coupon-guess limiter); `ShippingAdminTest` (system.configure on every route, rate supersede and audit, validation, zones, districts, unmatched list, default swap); `CartShippingEstimateTest` (cart shows no amount before a district); `ShippingConcurrencyTest` (default-zone swap race, rate insert during pricing; real processes, no RefreshDatabase). Ported from `backend/tests/spec-21-shipping`. Order-creation cases are in `spec-11-checkout/` (Step 14) |
| `spec-19-whatsapp/` | `spec19` | Step 10 (spec 19): `WhatsAppLink` message/encoding/fail-closed rules, button on the product page (stock pairing, anchor attributes, no customer data, no tracking), single source of truth (`WhatsAppLinkTest`) |
| `spec-07-order-state-machine/` | `spec07` | Step 15 (spec 12): `StatusWriteGuardTest` (raw status writes refused outside the transition context); `OrderTransitionsTest` (every edge of 5.21 one test each, every forbidden pair refused with statuses unchanged, payment rejection / resubmission loop, shipment lifecycle and failure states, the DELIVERED and RETURNED cascades and their atomicity, status independence, history and audit rows, permission and actor-type checks, reasons, guest/registered parity); `OrderSideEffectsTest` (stock decrement at CONFIRMED and the uniform restore, coupon never restored, courier cancellation port: fail closed 501 / refusal 409 / success, the `order.confirmed` event once after commit with a throwing listener, marker cleared after every call, an architecture scan for status writes outside the service); `OrderConcurrencyTest` (the last unit, one confirmation applied once; real processes, no RefreshDatabase). Ported from `backend/tests/spec-07-order-state-machine` (the legacy suite only covered a subset of the table). The idempotent courier-sync entry point (`applyCourierStatusUpdate`) belongs to Step 18 (spec 15), which owns the `shipment_sync_events` shape |
| `spec-13-homepage-cms/` | `spec13` | Spec 17 section_type immutability (model guard) |
| `spec-22-storage/` | `spec22` | Step 7 (spec 06): product and category image upload/primary/reorder/alt text/delete over HTTP (`ProductImagesTest`, `CategoryImagesTest`), `StorageService` paths, private disk and failures (`StorageServiceTest`), signed private-file links (`PrivateFilesTest`), set-primary and image-limit races (`PrimaryImageConcurrencyTest`) |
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
| `spec-03-audit/audit.repository.test.ts` | `spec-03-audit/AuditLoggerTest` | |
| `spec-03-audit/auditLogs.api.test.ts` | `spec-03-audit/AuditLogPageTest` | |
| `spec-06-rbac/managers.service.test.ts` | `spec-06-rbac/ManagerServiceTest` | |
| `spec-04-security/rateLimit.api.test.ts` | `spec-04-security/RateLimitTest` | Counters live in the database cache store; the Express in-memory limiter cases become composite-key, back-off and shared-store cases. |
| `spec-04-security/uploadValidation.test.ts` | `spec-04-security/UploadValidatorTest` | |
| `spec-04-security/sanitizeHtml.test.ts` | `spec-04-security/HtmlSanitizerTest` | |
| `spec-04-security/securityHeaders.test.ts` | `shared/SecurityHeadersTest`, `spec-04-security/HardeningBaselineTest` | |
| `spec-04-security/paginationRegistry.invariants.test.ts` | `spec-04-security/PaginationRegistryTest` | Walks `Route::getRoutes()` for `lists` routes instead of the Express router. |
| `spec-04-security/adminHttpSurface.invariants.test.ts` | `spec-04-security/PaginationRegistryTest` (reset-route case) | The role-field and is_system_admin source scans are covered by `ManagerServiceTest` / `UserServiceTest`. |
| `spec-06-rbac/managers.api.test.ts`, `rbacMatrix.test.ts`, `requirePermission.test.ts` | `spec-06-rbac/ManagerPagesTest`, `RbacMatrixTest`, `AdminAuthTest` | Pages and gates replace the JSON API and `requirePermission`. |
| `spec-06-rbac/permissions.service.test.ts` | `spec-06-rbac/RbacMatrixTest` | |
| `shared/resetAdminPassword.script.test.ts` | `shared/SystemAdminTest` | Also covers `SystemAdminSeeder` and `StrongPassword`. |
| `spec-06-rbac/permissions.seed.test.ts` | `spec-06-rbac/PermissionSeedTest` | |
| `spec-06-rbac/permissions.repository.test.ts` | `spec-06-rbac/PermissionServiceTest`, `spec-06-rbac/PermissionGrantConcurrencyTest` | |
| `spec-05-catalogue/catalogue.schema.test.ts` | `spec-05-catalogue/CatalogueSchemaTest` | The second-primary-image case is in `spec-23-conversion/GeneratedColumnUniquesTest`. |
| `spec-22-storage/productImages.api.test.ts` | `spec-22-storage/ProductImagesTest`, `CategoryImagesTest`, `StorageServiceTest`, `PrimaryImageConcurrencyTest` | Supabase bucket fakes become `Storage::fake()`. The signed-URL read cases of `paymentProof.api.test.ts` are in `PrivateFilesTest`. |
| `spec-22-storage/paymentProof.api.test.ts`, `paymentResubmission.api.test.ts` | not yet ported | They test the checkout payment routes (orders, Transaction ID, resubmission); they are ported with Step 14 (spec 11), which reuses `StorageService` and the signed-link pattern from this step. |
| `shared/geography.repository.test.ts` (cases 6 to 10) | `shared/GeographySchemaTest` | The read functions (cases 1 to 5) come with `GeographyService`. |
| `spec-13-homepage-cms/homepageSections.sectionTypeImmutable.test.ts` (schema part) | `spec-13-homepage-cms/SectionTypeImmutableTest` | The trigger is replaced by the model guard; the API part comes with the CMS admin (step 20). |

Not yet ported (later steps): `geography.api` and geography reads (with `GeographyService`), `safeFetch` (step 6),
`courierLocationMapping` (step 17).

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
