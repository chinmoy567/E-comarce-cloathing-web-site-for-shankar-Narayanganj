# 07 — Storefront Catalogue: Browsing, Search, Product Detail, and SEO Foundation

## Goal

After this slice the public storefront exists and is indexable: customers can browse categories, list and filter products, search, and open a product detail page with variant selection and live stock status — all server-rendered by Laravel controllers and Blade views that receive only customer-safe fields. The SEO foundation required by §1.1 is complete for these pages (per-page head tags, slugs, canonical URLs, Open Graph, JSON-LD, `sitemap.xml`, `robots.txt`), and the shared `<x-product-card>` Blade component that §13.9 requires every later listing to reuse is built here. No cart, no checkout, no CMS-driven homepage yet.

## Requirement references

- `01-overview.md` §1.1 — SEO is a first-class stack item: server-side rendering of every public page, per-page head tags, dynamic product and category metadata, sitemap and robots.txt, canonical URLs, Open Graph, JSON-LD, SEO-friendly URLs.
- `02-customer.md` §2 — customers can browse products by category; search and filter products; view detailed product information; select variants such as size, colour, age group and other options; purchase across the listed product categories. All of this is available without an account.
- `05-admin-operations.md` §5.1 — `Active`/`Inactive` visibility; `Featured` as an independent flag (only an Active, Featured product is ever surfaced on the storefront); `Out of Stock` derived from stock data and "displayed where applicable."
- `13-homepage-cms.md` §13.9 — a single reusable product card (`<x-product-card>`: image, name, price, discounted price, discount indicator, Featured indicator, out-of-stock state, wishlist action, product link) shared by every place products are listed, including category pages and search results — not reimplemented per section.
- `13-homepage-cms.md` §13.15 — server-side rendering (with short-lived caching); pre-sized responsive images; lazy loading below the fold; avoid N sequential client requests.
- `12-whatsapp-contact.md` §12.3 — the product detail page shows **Buy Now + Chat on WhatsApp** when in stock, and **Add to Wishlist + Chat on WhatsApp** when out of stock (the button itself is built in spec 19; this slice establishes the stock-driven layout it plugs into).
- `08-analytics-meta.md` §6.2 — `PageView`, `ViewContent` (product detail view), and `Search` are storefront events (fired in spec 18; this slice defines where they attach).
- `11-security-hardening.md` §11.3 (public per-IP ceiling), §11.4 (mandatory pagination), §11.6 (input validation; output escaping of user-supplied content).
- Skills: `seo` §1–8 (the full SEO contract), `frontend` §2, §5, §9, §10, `design` (Product Listing Page, Product Detail Page, navigation, breakpoints), `security` §8 (public endpoints return only customer-safe models).

## Depends on

- **01** — conventions, pagination, exception taxonomy, Tailwind design tokens, Blade layouts, `resources/js/api.js`.
- **04** — `public-ceiling` rate limiter, CSP (`img-src 'self'` covers same-origin images).
- **05** — `categories`, `products`, `product_variants`, attributes, slugs, derived out-of-stock.
- **06** — `product_images`, public image URLs, `<x-product-image>`.

## Scope

**In scope**

- Public pages and their controllers: category tree, product list (filter/sort/paginate), product detail by slug, search, plus the data source for `sitemap.xml`. A small JSON variant of the list endpoint exists only where an Alpine.js component needs it (filter drawer "load more").
- A customer-safe product projection (`App\Services\Catalogue\PublicProductService`) shared by every public page and JSON route.
- Storefront Blade pages: category listing (`/category/{slug}`), product listing with filters (`/products`), product detail (`/product/{slug}`), search results (`/search`).
- Shared Blade components: `<x-product-card>`, `<x-product-grid>`, `<x-variant-selector>` (Alpine.js), `<x-price>`, `<x-stock-badge>`, `<x-breadcrumbs>`, storefront header/bottom-navigation/footer in `layouts/storefront.blade.php`.
- SEO: an `<x-seo>` head component fed by each controller, canonical URLs, Open Graph, JSON-LD (`Product`, `BreadcrumbList`, `Organization`/`WebSite`), `SitemapController` (`/sitemap.xml`), `RobotsController` (`/robots.txt`), and slug-change redirects.
- Storefront navigation shell including the **Track Order** entry point placeholder (header, mobile menu, footer) whose page is built in spec 15.

**Out of scope / deferred**

- Cart and wishlist behaviour — deferred to spec **09** (the card's wishlist/cart buttons render here but call handlers that spec 09 implements).
- CMS-driven homepage — deferred to spec **17**; `/` in this slice is a simple non-CMS landing page listing categories and featured products, replaced by the CMS renderer later.
- The WhatsApp button — deferred to spec **19** (the layout slot exists here).
- Meta Pixel `ViewContent`/`Search` firing — deferred to spec **18**.
- Customer account pages — deferred to spec **08**.
- Track Order page itself — deferred to spec **15**.
- Product reviews/ratings — not defined by any PRD (see spec 05 Open questions 1); the card renders no rating.

## Database changes

Migration file: `database/migrations/2026_12_01_000500_create_slug_history_tables.php`

No new business tables. Two additions supporting this slice's requirements:

### `product_slug_history`

Supports the `seo` skill §2 rule that a slug change must not silently 404 an indexed URL.

| Column | Type | Null | Notes |
| --- | --- | --- | --- |
| `id` | `char(36)` | NOT NULL | PK |
| `product_id` | `char(36)` | NOT NULL | FK → `products(id)` ON DELETE CASCADE |
| `old_slug` | `varchar(100)` | NOT NULL | |
| `created_at` | `datetime(6)` | NOT NULL | `CURRENT_TIMESTAMP(6)` |

- `UNIQUE (old_slug)` — an old slug can never collide with a live slug or another history row; the product-create path checks both tables before assigning a slug.
- Written by spec 05's product-update service whenever `slug` changes.

An equivalent `category_slug_history` table with the same shape.

### Search

MySQL has no `tsvector` or trigram index. Search uses a bound `LIKE` on the case-insensitive `utf8mb4_unicode_ci` collation:

```php
$like = '%'.addcslashes($q, '%_\\').'%';
$query->where(fn ($w) => $w->where('name', 'like', $like)->orWhere('sku', 'like', $like));
```

This is the same substring behaviour the original `ILIKE`/trigram search gave for the queries customers actually type (product and garment names, often transliterated Bangla terms that an English stemmer would mangle anyway). At this catalogue size a table scan of active products is fast. If the catalogue grows large, a MySQL `FULLTEXT` index on `(name, sku)` with the `ngram` parser is the upgrade path; it changes ranking behaviour, so it is an owner decision (spec 23 O-4). No migration is needed for search in this slice.

## Backend work

### Customer-safe product projection

One shared mapper, used by **every** public endpoint in this slice and by specs 09, 11, and 17. Public responses never contain internal-only fields.

```text
PublicProductSummary (array shape built by PublicProductService::summary())
  slug            the public identifier; internal UUIDs are not exposed
  name
  categorySlug
  price           lowest active-variant price (decimal string, formatted by formatBdt())
  compareAtPrice  nullable
  discountPercent nullable; derived, presentational only
  isFeatured
  isOutOfStock    derived from stock (§5.1) — never a stored status
  primaryImage    { url, srcset, altText } | null

PublicProductDetail = PublicProductSummary +
  sku             omitted entirely when null (§12.5)
  description     sanitized at storage (spec 04), printed with {!! !!} only because it is sanitized
  images          [{ url, srcset, altText }]
  attributes      [{ type: SIZE|COLOUR|AGE_GROUP|OTHER, name, values: [{ id, value }] }]
  variants        [{ id, attributeValueIds[], price, compareAtPrice, isOutOfStock }]  (derived per variant)
  breadcrumbs     [{ name, slug }]
```

Deliberately absent from both shapes: raw database primary keys for products and categories, `stock_quantity` as a number, `weight_grams`, `low_stock_threshold`, `created_by`, cost or margin data, and any Inactive product or variant. Per the `security` skill §8, exact stock counts are not published — only the derived boolean — so the storefront cannot be used to scrape inventory levels. Because Blade views receive this array rather than Eloquent models, a view cannot accidentally print an internal column. Variant `id` **is** exposed (in the variant selector's data and the add-to-cart form) because the cart and order flows (specs 09, 11) must reference a specific variant; it is an opaque identifier that grants nothing on its own, and every order path revalidates it server-side.

### Routes

All public, no authentication, all covered by the global `public-ceiling` limiter (§11.3). Pages live in `routes/web.php`; the JSON variants in `routes/api.php`.

| Method | Path | Notes |
| --- | --- | --- |
| `GET` | `/products` | Blade page: filter + sort + paginate |
| `GET` | `/category/{slug}` | Blade page: category listing (includes subcategories) |
| `GET` | `/product/{slug}` | Blade page: detail; resolves slug history |
| `GET` | `/search` | Blade page: query + paginate |
| `GET` | `/api/catalogue/categories` | JSON: active tree (bounded, small), for the navigation drawer |
| `GET` | `/api/catalogue/products` | JSON: same filters, for Alpine.js "load more" |
| `GET` | `/sitemap.xml` | XML from the same visibility scope (see SEO) |

```text
ProductListRequest (Form Request for /products, /category/{slug} and /api/catalogue/products)
  category        nullable|string   category slug; includes its subcategories
  attribute_value nullable|array    attribute value ids (size, colour, …)
  min_price       nullable|numeric|min:0
  max_price       nullable|numeric|gte:min_price
  in_stock_only   boolean
  featured        boolean
  sort            nullable|in:newest,price_asc,price_desc   (no 'rating' — no rating system exists)
  page            integer|min:1
  page_size       integer|between:1,48
  → LengthAwarePaginator of PublicProductSummary plus available filter facets

SearchRequest
  q               required|string|between:2,100
  page, page_size as above
```

### Visibility rules — enforced server-side in one place

A single `Product::scopeVisibleOnStorefront()` query scope is applied by every public page and JSON route:

- `products.status = 'ACTIVE'`.
- The product's category and, where nested, its parent are `ACTIVE`.
- Only `product_variants.is_active = true` variants contribute price and stock.
- A product whose every variant is inactive is excluded entirely.

`isOutOfStock` products **are** still listed and still have a detail page — out-of-stock is "displayed where applicable" (§5.1), and §12.3 requires an out-of-stock product page showing Add to Wishlist + Chat on WhatsApp, which is only possible if the page exists. The `inStockOnly` filter lets the customer hide them. (The exclusion rule in §13.5 applies specifically to *automatic homepage carousel selection*, not to category browsing — spec 17 applies it there.)

`is_featured` alone never surfaces anything: the `featured` filter is `status = 'ACTIVE' AND is_featured = 1`, matching §5.1's "only an Active, Featured product should ever be surfaced on the storefront."

### Slug resolution and redirects

`GET /product/{slug}` (`Storefront\ProductController@show`):

1. Look up a live `products.slug`. Found and active → return detail.
2. Not found → look up `product_slug_history.old_slug`. Found → `return redirect()->route('storefront.product', $currentSlug, 301)`.
3. Otherwise → `404 NOT_FOUND` with a generic message.

An `INACTIVE` product returns `404`, not `403` — the storefront must not confirm that a hidden product exists.

### Search behaviour

- `q` trimmed, 2–100 characters, rejected otherwise with `VALIDATION_ERROR`.
- Bound `LIKE '%q%'` match on `name` and `sku` (wildcards in `q` escaped), ordered with exact-prefix matches first (`ORDER BY name LIKE 'q%' DESC, created_at DESC`).
- Scoped by `visibleOnStorefront()`.
- Always paginated (§11.4).
- The query string is echoed back **escaped** (`{{ $q }}` in Blade), rendered as text, never as HTML (§11.6, input validated and output escaped).

### Caching

Public catalogue pages and JSON responses set `Cache-Control: public, max-age=60, stale-while-revalidate=300` for anonymous visitors (pages for a signed-in customer send `private`, because the header shows their cart count). Expensive parts (the category tree, facet counts) are cached in the database cache for 300 seconds and cleared when an admin edits the catalogue, satisfying §13.15's server-side rendering with short-lived caching. No private data is ever in the cached fragments, so shared caching is safe — which is itself a reason the projection above excludes everything internal.

## Frontend work

Storefront Blade views under `resources/views/storefront/`, extending `layouts/storefront.blade.php`.

### Shell

- **Mobile header (56px)**: hamburger | logo (≤28px) | cart icon with badge. Bottom tab navigation (56px, 5 tabs: Home, Categories, Search, Cart, Account), active state `#DC143C`. Hamburger drawer at 80% viewport width with categories, customer section, and help links. All per the `design` skill's Navigation section.
- **Track Order** appears in the header navigation (desktop), the mobile menu, and the footer, using exactly that label (§4.14.8, §4.14: "a single, clearly-labelled **Track Order** entry point, using the label 'Track Order'"). The route is the named route `storefront.track-order` at `/track-order`; the page itself arrives in spec 15, so until then the link is present in navigation and the route is added with the page.
- English-only chrome, no Bangla in UI text (`design` §2).

### Pages

**`/` (interim landing)** — categories grid plus a featured-products grid. Explicitly replaced by the CMS-driven homepage in spec 17; built minimally here so the site is navigable and the SEO/`Organization` schema has a home.

**`/category/{slug}` — category / product listing** (`design`: Product Listing Page)
- Header with search and a filter toggle ("Filters" + icon, indicating active filter count).
- Filter drawer: category, size, colour, price range, in-stock only. Sort dropdown: New, Price (Low to High), Price (High to Low) — **no "Rating"** option, since no rating system is specified by any PRD.
- Product grid: 2 columns mobile, 3 tablet, 4 desktop, 8px gap.
- Server-rendered pagination links, optionally upgraded to Load More by Alpine.js calling `/api/catalogue/products`; the underlying query is always paginated.
- States: empty ("No products found" plus a clear-filters action), error (message plus retry), success; Load More shows a skeleton while fetching.

**`/product/{slug}` — product detail** (`design`: Product Detail Page)
- Back + cart header; swipeable full-width square gallery with indicator dots (Alpine.js + CSS scroll snap, no thumbnail row); name (20px bold); price block (strikethrough compare-at in 14px gray, current price 18px bold `#DC143C`, discount badge); stock status; size selector as 44×44px buttons (selected `#DC143C` on white text, unselected white with red border, unavailable combinations greyed and disabled); colour selector; quantity selector; primary action; wishlist action; collapsible description; related products (same category) using the same `<x-product-card>`.
- **Action row is stock-driven per §12.3**: in stock → `Buy Now` + WhatsApp slot; out of stock → `Add to Wishlist` + WhatsApp slot, with no Buy Now. The WhatsApp slot renders nothing until spec 19.
- Variant selection (Alpine.js `<x-variant-selector>`, fed the `variants` array as JSON via `@js()`) disables combinations with no active variant and shows per-variant out-of-stock state, derived from the server's per-variant flag — never computed from a stock number, because none is sent.

**`/search`** — the query as a heading (escaped), the same `<x-product-grid>`, an empty state suggesting categories.

### `<x-product-card>` — built once, used everywhere (§13.9)

Attributes: image, name, price, compare-at price, discount indicator, Featured indicator, out-of-stock state, wishlist action, product link. Exactly the field list §13.9 specifies. Spec 09 (wishlist), 17 (homepage carousels), and any later listing use this component; reimplementing it per section is a spec violation.

Card spec: 1px `#E5E7EB` border, 8px radius, 12px padding, square image, name 14px/700 clamped to 2 lines, price 16px/700 `#DC143C`, out-of-stock overlay badge, full-width 44px action buttons.

### SEO implementation (`seo` skill, §1.1)

- **One head component** — every public view sets its head through `<x-seo>` (title, description, canonical, robots, Open Graph, Twitter, JSON-LD) from values the controller passes. No view writes its own `<title>` or meta tags outside it.
- **Per-entity metadata** — product title/description from that product's own name and description, with a store-level fallback when a field is empty (never an empty or `undefined` title).
- **Canonical URL** on every indexable page, built by `App\Support\SiteUrl::canonical($path)` from `config('site.url')` (`APP_URL`, the official origin `https://frabrilike.com`, which a staging copy overrides in its own `.env`) + the canonical path. A product reachable from multiple category paths canonicalizes to the single `/product/{slug}` URL. This same canonical builder is used by spec 19's WhatsApp link, so the two cannot drift (`seo` §4).
- **Brand identity** — titles use the `<Page> | Frabrilike` template (`page_title()` helper) and `og:site_name` is `Frabrilike`, both read from `config/site.php` (`01-overview.md` §1.0). No placeholder store name is ever rendered.
- **Open Graph** — `og:title`, `og:description`, `og:image` (the product's real primary image, JPEG fallback variant from spec 06, ≥1200×630 where the source allows), `og:type`, `og:url`; plus `twitter:card`.
- **JSON-LD**, generated server-side from the same data the page renders (never a second copy):
  - `Product` on `/product/{slug}` — name, image, description, `offers` with `priceCurrency: "BDT"`, `price`, and `availability` mapped from the derived stock flag. Printed with `json_encode(..., JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG)` inside a CSP-nonced `<script type="application/ld+json">`.
  - `BreadcrumbList` on category and product pages, matching the visible breadcrumbs.
  - `Organization` + `WebSite` on `/` — `name: "Frabrilike"` and `url: "https://frabrilike.com"` from the shared site config (`01-overview.md` §1.0).
- **`/sitemap.xml`** (`SitemapController`, cached one hour in the database cache) — built from the same `visibleOnStorefront()` scope: all Active products and Active categories with `<lastmod>`. Excludes Inactive/draft content and every admin route. Out-of-stock products are **included**, because they remain live, purchasable-later pages with a real detail view; the `seo` skill's exclusion of "out-of-stock" content is applied to products that are Inactive, which is how the store actually hides items.
- **`/robots.txt`** (`RobotsController`; no static `public/robots.txt`) — allows storefront routes; disallows `/admin`, `/api`, `/account`, `/cart`, `/checkout` and any preview path (§13.12's preview must not be crawlable); references the canonical sitemap URL on the configured domain (`https://frabrilike.com/sitemap.xml` in production).
- **Slug-change redirects** — the `/product/{slug}` route issues a real `301` to the current slug for a historical slug.
- **Rendering** — every product and category page is fully server-rendered by Blade; core indexable content (name, description, price, images) is in the initial HTML. Alpine.js only adds interactivity on top (`seo` §7).

### Performance (`design` Performance targets, `seo` §8)

`<x-product-image>` with correct `srcset`/`sizes`, `fetchpriority="high"` on the first gallery image and `loading="lazy"` elsewhere, explicit `width`/`height` to prevent layout shift, CSS and JS from the Vite build (minified, hashed, long-cached), no autoplay media, no gradients/blur/shadow effects beyond the card's subtle border.

## Security requirements

- **Public pages and JSON routes receive only the customer-safe projection** (`security` §8) — no internal primary keys for products/categories, no exact stock counts, no cost/margin fields, no `created_by`, and no Inactive entity. An added field must be deliberately added to `PublicProductService`, so leakage requires an explicit act rather than an oversight.
- **Hidden products are indistinguishable from nonexistent ones** — `404` for both, so the catalogue cannot be probed for unreleased items.
- **No authorization is implied by these routes.** They are intentionally unauthenticated (§2: browsing requires no account); a session is read only to show the cart count and is never required (`frontend` §5).
- **Input validation** on every query parameter via Form Requests, with bounded `page_size` (≤48), bounded `q` length, and numeric price bounds (§11.6, §11.4).
- **No raw SQL string concatenation** for search — the `q` value is bound as a parameter into the `LIKE` (with `%`/`_` escaped) (§11.6, `security` §6).
- **Stored product descriptions were sanitized at write time** (spec 04/05) and are the only field printed unescaped; every other value is printed with `{{ }}`, because §11.6 requires validation and escaping both.
- **The search term is escaped when echoed**, closing the reflected-XSS path on `/search`.
- **Public per-IP rate ceiling** applies to all of these routes (§11.3).
- **`robots.txt` disallows `/admin` and `/api`** (`seo` §3), and no admin route emits indexable metadata.
- No database credential, API key or secret reaches any storefront view or script (`frontend` §1, §4).

## Data integrity / idempotency

These are read-only endpoints, so the integrity concerns are consistency rather than duplication:

- **One visibility rule, one place.** `visibleOnStorefront()` is the single definition of "visible on the storefront"; category listing, search, sitemap, and (later) homepage carousels all use it, so a product cannot be hidden in one surface and visible in another.
- **Out-of-stock is always derived** from `product_variants.stock_quantity` at query time (§5.1). No cached or denormalized stock flag exists to drift.
- **JSON-LD and visible content share one data source**, so structured data cannot claim a price or availability the page does not show (`seo` §6).
- **Sitemap and live visibility share one source** — the sitemap uses the same scope, so a hidden product cannot remain listed in `sitemap.xml` for longer than its one-hour cache (cleared on catalogue edits) (`seo` general rules).
- **Slug history is unique across live and historical slugs**, so a redirect can never form a loop or shadow a live product.
- Cached fragments and shared-cacheable responses carry no personalized data, so a shared cache cannot leak one customer's view to another.

## Acceptance criteria

1. `/products` and `GET /api/catalogue/products` show only `ACTIVE` products in `ACTIVE` categories, paginated, and never more than 48 rows.
2. Setting a product to `INACTIVE` in the back-office removes it from the listing, from search, from the sitemap, and makes `/product/{slug}` return `404` — not `403`.
3. `/product/{slug}` for a product whose variants are all out of stock shows the out-of-stock state **and still renders the product page**.
4. No page or JSON response in this slice contains a `products.id`, `categories.id`, `stock_quantity`, `weight_grams`, or `created_by` value (asserted by scanning the rendered HTML and JSON).
5. A product whose slug was changed: requesting the old slug returns `301` and the browser lands on the new URL with a `200`.
6. `/search?q=panjabi` shows matching active products; `q=a` and a 200-character `q` both fail validation (400 for JSON, error message on the page).
7. Searching for `<img src=x onerror=alert(1)>` renders the term as visible text on `/search` and executes nothing.
8. Two different product pages render different `<title>`, `<meta name="description">`, `og:title`, `og:image`, and `Product` JSON-LD — verified by fetching both HTML documents, not by the presence of `<x-seo>` in the view.
9. The `Product` JSON-LD `offers.price` and `availability` match the price and stock state visible on the page.
10. Every indexable page emits exactly one `<link rel="canonical">` pointing at `APP_URL` (`https://frabrilike.com` in production) + the canonical path.
11. `/sitemap.xml` lists every Active product and category and no Inactive one; all URLs use the configured canonical domain (`frabrilike.com` in production).
12. `/robots.txt` disallows `/admin` and `/api` and references the sitemap.
13. `curl` of `/product/{slug}` (no JavaScript) shows the product name, description, price, and image in the HTML.
14. The product detail page for an in-stock product shows `Buy Now` and a WhatsApp slot; for an out-of-stock product it shows `Add to Wishlist` and the WhatsApp slot, with no `Buy Now` (§12.3).
15. Selecting a size with no active variant is not possible — the control is disabled.
16. The sort dropdown offers New / Price ascending / Price descending and **no Rating option**.
17. At 375px, the listing grid is 2 columns with no horizontal scroll; at 320px nothing overflows; at 768px it is 3 columns.
18. Lighthouse on `/product/{slug}` scores ≥ 80 on performance with images lazy-loaded below the fold and no layout shift from the gallery.
19. No view or compiled asset contains a database credential, `APP_KEY`, or a provider secret (`grep` over `resources/` and `public/build/`).
20. The header, mobile menu, and footer each contain a link labelled exactly "Track Order".

## Tests required

Per the `test` skill §5 (standard coverage) plus the `seo` skill's "verify with real output" rule. The high-risk business rules touched here are visibility and derived stock. Folder `tests/spec-07-storefront/`.

1. **Visibility scope** (§5.1) — Inactive product, product in an Inactive category, and product with only inactive variants are each absent from list, search, detail, and sitemap. One test per case, since each is a separate way to leak an unpublished item.
2. **Hidden ≠ forbidden** — an Inactive product's detail endpoint returns `404`, never `403` or a differentiated message.
3. **Out-of-stock is derived and still browsable** (§5.1, §12.3) — a fully out-of-stock product is listed and has a detail page; its flag flips when stock is restored with no status write.
4. **Featured requires Active** (§5.1 note) — an Inactive+Featured product never appears in a `featured=true` query.
5. **Customer-safe projection** (`security` §8) — a snapshot test asserting the exact key set of the `PublicProductSummary` and `PublicProductDetail` arrays, so adding an internal field to the model cannot silently leak it.
6. **Slug redirect** (`seo` §2) — old slug → `301` to the current slug; an unknown slug → `404`; history slug and live slug cannot collide.
7. **Search injection safety** (§11.6) — quotes, `%`, `_`, `--`, and backslashes in `q` are bound as parameters and escaped for `LIKE`, and return results or empty, never an error or an injected query.
8. **Reflected-XSS on search echo** (§11.6) — the term renders as text.
9. **Pagination bounds** (§11.4) — `pageSize=1000` is rejected; the default is applied when omitted.
10. **Per-entity metadata** (`seo` §1) — fetch two product pages and assert different titles, descriptions, OG images, and JSON-LD. The skill explicitly requires verifying real output rather than code presence.
11. **JSON-LD matches visible content** (`seo` §6) — price and availability in the structured data equal those rendered.
12. **Canonical correctness** (`seo` §4) — one canonical per page, on the configured domain, and a product reached via a category path still canonicalizes to `/product/{slug}`.
13. **Sitemap/robots correctness** (`seo` §3) — Inactive content excluded; `/admin` and `/api` disallowed.
14. **Public ceiling applies** (§11.3) — exceeding the per-IP limit on a catalogue route returns `429` (the limiter pair required by the `test` skill §4 for each matrix endpoint).
15. **`<x-product-card>` is shared** (§13.9) — a test rendering the category page, search page, and related-products section and asserting each uses the same component markup (a `data-component="product-card"` hook), so spec 17 inherits it rather than forking it.

## Open questions / assumptions

1. **URL structure.** No PRD specifies storefront paths beyond §1.1's "SEO-friendly URLs" and §4.14.8's `/track-order` example. *Assumption (decided; supersedes the earlier `/p/` and `/c/` draft):* `/product/{slug}` for products and `/category/{slug}` for categories — short, stable, the same URLs the original Next.js site used (so indexed links survive the conversion), and keeping a product on one canonical path regardless of the category it was browsed from (`seo` §4). `/track-order` matches the PRD's own example.
2. **Sort by rating.** The `design` skill's listing page lists "Rating" as a sort option and shows a rating on the product card, but no PRD defines reviews or ratings anywhere. *Assumption:* omit both. **Flagged** as the same design-vs-PRD conflict raised in spec 05: CLAUDE.md §1 ranks requirement files above the design system.
3. **Out-of-stock products in the sitemap.** The `seo` skill says to exclude "out-of-stock, unpublished/draft, or admin-only content," while §5.1 treats out-of-stock as a transient derived display state of a live product and §12.3 requires the page to exist and offer WhatsApp contact. *Assumption:* exclude Inactive products (the real "unpublished" state) and include out-of-stock ones, since de-indexing a temporarily out-of-stock product and re-indexing it on restock would churn the index for a state that changes hourly. **Flagged as a genuine skill-vs-PRD tension**; if the client prefers strict adherence to the skill, the sitemap query adds an in-stock condition and nothing else changes.
4. **Search implementation.** No PRD specifies search behaviour beyond §2's "search and filter products." *Assumption:* a bound MySQL `LIKE` substring search, no external search service (which would be a new technology, barred by CLAUDE.md §2). `FULLTEXT` is the optional upgrade (spec 23 O-4).
5. **Related products.** The `design` skill's product page includes a related-products row; no PRD defines the selection rule. *Assumption:* most recent Active products in the same category, excluding the current one — the narrowest reading that adds no new concept.
6. **`/` before the CMS homepage.** §13.1 requires the homepage to be rendered entirely from CMS content, which does not exist until spec 17. *Assumption:* an interim, non-CMS landing page here, explicitly replaced in spec 17. The alternative — leaving `/` broken until spec 17 — would leave the app in a non-working state, which the slicing rules forbid.
7. **Currency and formatting.** No PRD states a currency formatter, but the `design` skill fixes `৳ 1,500.00` with a comma thousands separator, and §6.5 fixes `BDT` as the currency code for analytics and JSON-LD. *Assumption:* one shared `formatBdt()` helper (PHP, also exposed to Alpine.js) used by every price display and one `BDT` constant used by JSON-LD and (later) Meta events, so display and structured data cannot disagree.

---

## Historical note: original implementation status

An earlier version of this file carried a delivery report for the original Express/TypeScript implementation (order tables, state-machine services, admin order routes and Vitest suites, mislabelled "Spec 07"). That report described code in `backend/`, which is now the reference implementation for the Laravel conversion (spec 23), not the target. It was removed from this spec to keep it about the storefront slice. The original report is in git history, and the behaviour it described is specified for Laravel in specs 11–13.
