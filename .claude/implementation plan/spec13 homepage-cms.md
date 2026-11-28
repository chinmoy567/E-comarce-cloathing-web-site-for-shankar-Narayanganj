# Spec 13 — CMS-Driven Homepage & Campaign System — Implementation Plan

> Covers PRD `13-homepage-cms.md`, built as implementation spec **17** (`.claude/implementation specs/17-homepage-cms-and-campaigns.md`). The "spec 13" name follows the PRD number; tests live in `tests/spec-13-homepage-cms/`.

## Context

Builds the CMS homepage in Laravel: campaigns, homepage sections, join tables, per-type `content_config` validation, server-evaluated scheduling, product resolution (automatic/manual, `ON_SALE`), the homepage controller, the six Blade section components, the admin Homepage Builder, campaigns admin, image upload through spec 06's pipeline, and the authenticated preview. Reference implementation: `backend/migrations/0010_homepage_cms.sql`, `backend/src/services/homepageCms/*`, `frontend/src/components/homepage/*`, admin content pages.

## 1. Database

`database/migrations/2026_12_01_001500_create_homepage_cms_tables.php`: `campaigns`, `homepage_sections`, `homepage_section_products`, `homepage_section_categories`, `campaign_products`, `campaign_categories`. `section_type`/`status` as `varchar(32)` + CHECK (`SectionType`, `CmsStatus` enums), `content_config`/`hero_content`/`visual_theme` as `json`, schedule columns `datetime(6)` UTC, schedule CHECKs, display-order CHECK.

**`section_type` immutability** — enforced by the update Form Request (field rejected) and a `HomepageSection::updating()` guard; the PostgreSQL trigger is not recreated (spec 23 §4.4).

**Images** — stored through spec 06's `StorageService` on the public disk, registered in `storage_objects` (the final schema has it; the earlier "no tracking table" decision is superseded).

## 2. Image upload

`POST /admin/homepage/images?kind=section-desktop|section-mobile|campaign-hero` — `can:cms.manage`, `throttle:auth-ceiling`, upload body limit, spec 06 validation and re-encoding; returns the absolute public URL.

## 3. Backend — sections and campaigns

- `app/Services/Cms/` — `ContentConfigRules` (one rule set per type, unknown keys rejected), `Visibility::compute()` (DRAFT / DISABLED / SCHEDULED / EXPIRED / ACTIVE from server time), `ProductResolution` (LATEST / FEATURED / CATEGORY / ON_SALE via `visibleOnStorefront()`; automatic excludes out-of-stock, manual includes with badge), `HomepageService` (one pass, eager-loaded), `HomepageSectionService` (create with 100-section limit, update, reorder in one transaction, attachments as full ordered lists), `CampaignService`, `PreviewService`.
- `ON_SALE` = union of `compare_at_price > base_price` and products under a product/category-restricted active coupon (empty until §8.12 ships).
- Admin routes as in spec 17, all `can:cms.manage`; CMS lookups for products/categories so a `cms.manage`-only Manager can use pickers.

### Resolved design questions (carried forward)

1. `ON_SALE` as above. 2. Automatic excludes out-of-stock; manual includes with a badge. 3. Campaign `hero_content` uses the same optional fields as a HERO section. 4. `visual_theme` is a constrained enum (`accent`, `treatment`), never free CSS. 5. Multi-campaign metadata tie-break: lowest `display_order` wins. 6. A section is visible only while its own schedule **and** its campaign's are active. 7. `/` is replaced by the CMS homepage with a latest-products fallback when no section is published.

## 4. Validation

Form Requests per admin route; `cta_url` with `StorefrontOrHttpsUrl`; `CUSTOM_CONTENT.body` through `HtmlSanitizer` before storage.

## 5. Controllers & routes

`Storefront\HomeController`, `Admin\HomepageSectionController`, `Admin\CampaignController`, `Admin\HomepagePreviewController`, `Admin\CmsLookupController`, `Admin\HomepageImageController`.

## 6. Frontend

- Homepage: `storefront/home.blade.php` dispatching to `<x-home.hero|category-grid|product-carousel|campaign-banner|promo-banner|custom-content>`; one `<h1>`; `<picture>` mobile/desktop images; `<x-seo>` with campaign metadata override; `PageView` only.
- Admin: builder list with Publish/Disable/Enable, move up/down (one reorder request, revert on failure), section form per type with pickers, campaigns list/form, preview through the same components with a "Preview — not live" banner, `noindex`, `no-store`.

## 7. Security requirements

`cms.manage` on every admin route; sanitized rich text printed with `{!! !!}` only for `CUSTOM_CONTENT.body`; URL validation; preview never public; images via the shared pipeline only.

## Tests (`tests/spec-13-homepage-cms/`)

Spec 17's list: visibility per status/schedule, campaign-schedule dependency, product resolution per rule, manual order, out-of-stock handling, reorder atomic, attachments atomic, 100-section limit, `section_type` immutable, URL validation, sanitization, preview separation, one-pass homepage, shared product card.

## Verification

```bash
php artisan test --testsuite=spec13
```

Browser check as Admin: create a hero and a carousel, schedule a campaign, preview, publish, see `/` update within the cache window.
