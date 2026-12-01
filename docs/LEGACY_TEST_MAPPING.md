# Legacy test mapping (Step 24)

Every folder in `backend/tests/` (the old Vitest suite) against the Pest folder in
`laravel/tests/` that covers it. Counts are the number of `it(`/`test(` cases (legacy counts the
`.ts` files only, the `.js` files are compiled copies).

**How this was checked:** by folder, by file topic and by case counts, plus a keyword check of every
legacy file in `spec-13` (the folder where Pest has fewer cases). It is **not** a diff of every
single assertion. Pest cases are often larger (one case asserts what two legacy cases did), so a
higher Pest count does not prove a case is covered, and a lower count does not prove one is missing.

| Legacy folder | Legacy cases | Pest folder | Pest cases | Result |
| --- | ---: | --- | ---: | --- |
| `shared` | 101 | `shared` | 108 | Covered. `app.test`, `env.test`, `safeFetch.test` and `migrate.test` test the Express app, the Node env loader, the Node fetch wrapper and the SQL runner: they are replaced by `SecurityHeadersTest`, `RequiredConfigTest`, the Http-client timeout rules and `MigrationsTest` / spec 23 `SchemaParityTest`. |
| `spec-01-auth` | 125 | `spec-01-auth` (+ `spec-06-rbac/AdminAuthTest`, `shared/SystemAdminTest`) | 86 | Covered except what no longer exists. See below. |
| `spec-03-audit` | 13 | `spec-03-audit` | 19 | Covered |
| `spec-04-security` | 46 | `spec-04-security` | 65 | Covered |
| `spec-05-catalogue` | 78 | `spec-05-catalogue` | 83 | Covered |
| `spec-06-rbac` | 91 | `spec-06-rbac` | 96 | Covered |
| `spec-07-order-state-machine` | 63 | `spec-07-order-state-machine` | 64 | Covered |
| `spec-08-analytics-meta` | 58 | `spec-08-analytics-meta` | 68 | Covered |
| `spec-09-cart-wishlist` | 20 | `spec-09-cart-wishlist` | 52 | Covered |
| `spec-10-coupon` | 79 | `spec-10-coupon` | 117 | Covered |
| `spec-11-checkout` | 35 | `spec-11-checkout` | 54 | Covered |
| `spec-12-admin-order-panel` | 40 | `spec-12-admin-order-panel` | 48 | Covered |
| `spec-13-homepage-cms` | 106 | `spec-13-homepage-cms` | 83 | Covered (all 26 legacy files matched by topic, see below) |
| `spec-14-courier` | 155 | `spec-14-courier` | 165 | Covered |
| `spec-15-tracking` | 60 | `spec-15-tracking` | 66 | Covered |
| `spec-16-risk-check` | 97 | `spec-16-risk-check` | 90 | Covered (`LegacyPort*` files hold the ported cases) |
| `spec-20-analytics-reports` | 41 | `spec-20-analytics-reports` | 73 | Covered |
| `spec-21-shipping` | 47 | `spec-21-shipping` | 61 | Covered |
| `spec-22-storage` | 44 | `spec-22-storage` | 72 | Covered |

## Legacy cases with no Pest equivalent, by design

These tested code that the Laravel conversion removes. Nothing was ported.

| Legacy file | Cases | Why there is no Pest case |
| --- | ---: | --- |
| `spec-01-auth/refreshTokens.repository.test.ts` | 8 | Refresh tokens do not exist. Laravel uses database sessions. |
| `spec-01-auth/requireAuth.test.ts` | 9 | The JWT `requireAuth` middleware does not exist. Guards are covered by `AdminAuthTest`, `CustomerAuthTest` and the spec 23 guard tests. |

## `spec-13-homepage-cms` topic check

Each legacy file and where the same rule is asserted in Pest:

- `campaigns.crud`, `cmsLookups.api`, `contentConfig.validation`, `homepageCms.adversarial`, `urlValidation`, `visualThemeConstrained`, `homepageCms.audit`, `homepageCms.permissions`, `homepageImages.upload`, `homepageSections.limit`, `reorder` → `CmsAdminApiTest`
- `homepage.campaignInteraction`, `emptyCarouselOmitted`, `imageFallback`, `noDuplicatedCatalogueData` (rename test), `ogImage`, `previewIsolation`, `publicProjection` (no `sku`/ids), `renderingOrder` (`display_order`), `serverTimeOnly`, `richTextSanitization` → `PublicHomepageTest`
- `productResolution.*` → `ProductResolutionTest`
- `visibility.unit` → `VisibilityTest`
- `sectionTypeImmutable` → `SectionTypeImmutableTest`

## Cases added or ported during Step 24

None of the legacy cases turned out to be missing, so nothing legacy was ported. The Step 24 review and
browser test added new regression cases instead (see the Step 24 line in `LARAVEL_BUILD_PROMPTS.md`).

Added in the second half of Step 24: `PurchaseEventTest` (server event_id equals the confirmation page id), `SecurityHeadersTest` (Pixel image host allowed, error beacon not), `PhoneTapTargetsTest`, `OldPageParityTest` (same title, description and canonical as the old Next.js pages). The spec-23 suite (`SchemaParityTest`, `CheckConstraintsTest`, `LegacyImportTest`) now also passes on MariaDB 10.6.21.

## Not done

A line-by-line comparison of every assertion in the 130 legacy files. If the owner wants that, it is a
separate task (about 1,400 legacy cases).
