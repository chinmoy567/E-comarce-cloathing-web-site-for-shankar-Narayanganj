# Implementation Plan — Spec 05: Catalogue Schema and Admin Catalogue Management

Builds categories, products, attributes, variants, product images (table), slug handling, the stock primitives, and the admin catalogue Blade screens, on Laravel/MySQL.

Spec: `.claude/implementation specs/05-catalogue-schema-and-admin-management.md`. Reference implementation: `backend/migrations/0005_catalogue.sql`, `services/products.service.ts`, `categories.service.ts`, `slug.service.ts`, `inventory.service.ts`, `routes/admin/catalogue.routes.ts`.

## Confirmed decisions

- Stock lives on variants only; every product has at least one variant.
- `compare_at_price` is presentational only.
- No ratings/reviews (no PRD defines them).
- Two category levels, enforced in the service.

## 1. Migration

`database/migrations/2026_12_01_000300_create_catalogue_tables.php`: `categories`, `products`, `product_attributes`, `product_attribute_values`, `product_variants`, `product_variant_values`, `product_images` — `char(36)` ids, `decimal(12,2)` money, `varchar(32)` + CHECK status/type, plain `UNIQUE (sku)` on products and variants, `primary_product_id` generated column + unique for one primary image, `CHECK (stock_quantity >= 0)`, `CHECK (compare_at_price IS NULL OR compare_at_price >= base_price)`. Product search uses `LIKE` (no trigram index in MySQL).

## 2. Models

`Category`, `Product`, `ProductAttribute`, `ProductAttributeValue`, `ProductVariant`, `ProductImage` with enum and `decimal:2` casts; `Product::scopeVisibleOnStorefront()` is added in spec 07.

## 3. Services (`app/Services/Catalogue/`)

`CategoryService`, `ProductService` (create with variants in one transaction, sanitize description, separate price/visibility/stock methods), `AttributeService`, `VariantService` (duplicate combination check), `SlugService` (`Str::slug(Str::ascii())`, retry on 1062, slug history written on explicit change), `InventoryService::decrementStock()` / `restoreStock()` (sorted by `variant_id`, conditional `UPDATE … WHERE stock_quantity >= ?`, assert inside a transaction, audit per variant).

## 4. Form Requests

`StoreCategoryRequest`, `UpdateCategoryRequest`, `StoreProductRequest`, `UpdateProductRequest` (rejects price/status/stock fields), `UpdatePriceRequest`, `UpdateVisibilityRequest`, `StoreVariantRequest`, `UpdateStockRequest` (reason required), attribute requests.

## 5. Controllers

`app/Http/Controllers/Admin/{CategoryController,ProductController,AttributeController,VariantController}.php`.

## 6. Routes

`routes/admin.php` group `/admin/catalogue` with `auth:admin`, `throttle:auth-ceiling`, and `can:<key>` per row of the spec's route table (price, visibility and stock each on their own route and permission).

## 7. Frontend

`resources/views/admin/catalogue/products/{index,form}.blade.php`, `categories/index.blade.php`, `attributes/index.blade.php`; Alpine.js for variant rows. Out-of-stock badge from the derived flag; price/visibility/stock controls inside `@can`.

## 8. Security checklist

Server-side permission per route; description sanitized before storage; prices only from the database; unknown fields rejected; slug never client-supplied; stock CHECK; audit on every stock and price change; no secrets in views.

## 9. Data integrity checklist

Conditional decrement; all-or-nothing multi-line decrement; one restore rule; slug UNIQUE; one primary image (generated-column unique); referenced catalogue rows never deleted (`PRODUCT_REFERENCED` once orders exist).

## 10. Tests (`tests/spec-05-catalogue/`)

The spec's 15 tests, including concurrency with two DB connections and the **deadlock-free lock ordering** test: two concurrent `decrementStock()` calls on the same two variants in opposite order both complete without MySQL error 1213.

## Open decisions carried from the spec (informational, not blocking)

Ratings omitted (design-vs-PRD conflict); variant-level stock; shipping fee owned by spec 21; two-level categories; age group as an attribute type.

## Implementation order

Migration → models → InventoryService (+ tests first, it is the risk) → SlugService → catalogue services → Form Requests → controllers/routes → Blade screens → remaining tests.

## Verification

```bash
php artisan migrate
php artisan test --testsuite=spec05
```

Browser check as Admin and as a Manager (credentials from `userid_password.md`): create a product with two variants, change price/visibility/stock, confirm audit rows.
