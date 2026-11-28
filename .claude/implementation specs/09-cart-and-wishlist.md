# 09 — Shopping Cart and Wishlist

## Goal

After this slice a customer — guest or registered, with no account required — can add product variants to a cart, change quantities, remove lines, and see a server-computed cart summary whose prices come from the catalogue rather than from the browser. A registered customer's cart and wishlist persist across devices; a guest's cart persists in an anonymous server-side cart bound to an httpOnly cart cookie, and merges into the account's cart if they later log in. This is the last slice before checkout, and its central rule is the one checkout inherits: **the cart never carries a price the client supplied**.

## Requirement references

- `02-customer.md` §2 — customers can add products to the shopping cart and add products to a wishlist; checkout starts from the cart; all of this works before and without registration.
- `02-customer.md` §2.9.1 steps 1–2 — the customer adds products to the cart **without logging in** and proceeds to checkout, landing directly on guest fields; there is no account step anywhere in that path.
- `02-customer.md` §2.9.3 step 5 — at order placement the backend re-validates "cart/order content validation (items still available, prices current)", identically for guest and registered.
- `03-payment-order.md` §3 — order creation re-checks cart contents and current product prices inside one transaction; the backend never trusts a client total.
- `05-admin-operations.md` §5.1 — stock is decremented at `CONFIRMED`, not at placement and **not at add-to-cart**; `Out of Stock` is derived from stock data.
- `10-coupon-discount.md` §8.15a — the Apply Coupon call sends "the current cart contents (product/variant IDs and quantities — **not client-computed prices or totals**)"; §8.14 — the backend looks up current valid product prices fresh from the catalogue; §8.16 — the backend never trusts a frontend-submitted subtotal, discount, or total.
- `13-homepage-cms.md` §13.9 — the shared `<x-product-card>` component includes a wishlist action, reused everywhere products are listed.
- `12-whatsapp-contact.md` §12.3 — an out-of-stock product shows **Add to Wishlist** + Chat on WhatsApp instead of Buy Now.
- `08-analytics-meta.md` §6.2 — `AddToCart` and `InitiateCheckout` are tracked events (fired in spec 18; this slice defines where they attach).
- `11-security-hardening.md` §11.3 (public ceiling), §11.4 (pagination, body limits), §11.6 (schema validation).
- Skills: `frontend` §2 (never compute totals client-side as authoritative), `backend` §2, `security` §3, §8, `design` (Shopping Cart page, Product card actions).

## Depends on

- **01** — conventions, Form Requests, exceptions, `resources/js/api.js`.
- **02** — `customers`, `DB::transaction()`.
- **04** — `public-ceiling` / `auth-ceiling` limiters.
- **05** — `products`, `product_variants`, prices, derived stock.
- **07** — `<x-product-card>`, `PublicProductSummary`, the storefront layout and its cart badge.
- **08** — customer sessions (`customer` guard) for persistence and merge.

## Scope

**In scope**

- `carts`, `cart_items`, `wishlist_items` schema.
- Anonymous cart identity: a long-lived, httpOnly `cart_token` cookie (encrypted by Laravel's `EncryptCookies`) bound to a server-side cart row.
- Cart API: get, add item, update quantity, remove item, clear.
- Server-computed cart summary (line prices, merchandise subtotal, availability flags) — computed from the catalogue on every read.
- Cart merge on login/registration.
- Wishlist routes (registered customers only) and the wishlist action on `<x-product-card>`.
- Cart and wishlist pages, cart badge, and the cart summary component.
- A `resolveCartForPricing()` service that specs 10 and 11 call to obtain authoritative line items.

**Out of scope / deferred**

- Coupon entry and discount preview — deferred to spec **10**; this slice's summary shows merchandise subtotal only.
- Shipping fee, order totals, checkout, and order creation — deferred to spec **11**.
- Stock decrement — deferred to spec **12**; §5.1 places it at `CONFIRMED`, so nothing in this slice reserves inventory.
- `AddToCart` / `InitiateCheckout` Pixel and CAPI events — deferred to spec **18**.
- Guest wishlist persistence — see Open questions 2.

## Database changes

Migration file: `database/migrations/2026_12_01_000700_create_cart_wishlist_tables.php`

### `carts`

| Column | Type | Null | Default | Notes |
| --- | --- | --- | --- | --- |
| `id` | `char(36)` | NOT NULL | UUID | PK |
| `customer_id` | `char(36)` | NULL | — | FK → `customers(id)` ON DELETE CASCADE; NULL for an anonymous cart |
| `token_hash` | `char(64)` | NULL | — | SHA-256 of the `cart_token` cookie value; NULL once owned by a customer |
| `status` | `varchar(16)` | NOT NULL | `'ACTIVE'` | `CHECK IN ('ACTIVE','CONVERTED','ABANDONED')`; `CartStatus` enum |
| `converted_order_id` | `char(36)` | NULL | — | Set by spec 11 when an order is created from this cart |
| `last_activity_at` | `datetime(6)` | NOT NULL | `CURRENT_TIMESTAMP(6)` | |
| `active_customer_id` | `char(36)` | — | generated | `AS (IF(status = 'ACTIVE', customer_id, NULL)) STORED` |
| `created_at` / `updated_at` | `datetime(6)` | NOT NULL | `CURRENT_TIMESTAMP(6)` | |

Status values come from the `App\Enums\CartStatus` backed enum.

- `UNIQUE (token_hash)` (plain; `NULL`s do not collide).
- Each customer has exactly one active cart: `UNIQUE (active_customer_id)` on the stored generated column (MySQL has no partial indexes) — this is what makes "merge into the customer's cart" a deterministic operation rather than a choice among several carts.
- A cart always has an owner of one kind (`customer_id IS NOT NULL OR token_hash IS NOT NULL`). MySQL rejects a `CHECK` on a column used by an FK with `ON DELETE CASCADE`, so this rule is enforced in `CartService` (every insert/update path sets one of the two) and pinned by a test (spec 23 §4.3).
- Index on `(status, last_activity_at)` for cleanup.

### `cart_items`

| Column | Type | Null | Default | Notes |
| --- | --- | --- | --- | --- |
| `id` | `char(36)` | NOT NULL | UUID | PK |
| `cart_id` | `char(36)` | NOT NULL | — | FK → `carts(id)` ON DELETE CASCADE |
| `product_variant_id` | `char(36)` | NOT NULL | — | FK → `product_variants(id)` ON DELETE RESTRICT |
| `quantity` | `int` | NOT NULL | — | `CHECK (quantity > 0 AND quantity <= 99)` |
| `added_at` | `datetime(6)` | NOT NULL | `CURRENT_TIMESTAMP(6)` | |
| `updated_at` | `datetime(6)` | NOT NULL | `CURRENT_TIMESTAMP(6)` | |

- `UNIQUE (cart_id, product_variant_id)` — one line per variant; re-adding increments rather than duplicating.

**No price column.** This is deliberate and load-bearing: §8.14 requires prices to be "looked up fresh from the catalogue… never trusted from the client," and §3 requires order creation to re-check "current product prices." Storing a price on the cart line would create a second, staler source of truth that some future code path would inevitably read. Prices are joined from `product_variants`/`products` on every read. The *order* snapshots prices (spec 11) — the cart never does.

### `wishlist_items`

| Column | Type | Null | Notes |
| --- | --- | --- | --- |
| `id` | `char(36)` | NOT NULL | PK |
| `customer_id` | `char(36)` | NOT NULL | FK → `customers(id)` ON DELETE CASCADE |
| `product_id` | `char(36)` | NOT NULL | FK → `products(id)` ON DELETE CASCADE |
| `created_at` | `datetime(6)` | NOT NULL | `CURRENT_TIMESTAMP(6)` |

- `UNIQUE (customer_id, product_id)` — makes add-to-wishlist idempotent.
- The wishlist holds **products**, not variants: §12.3's out-of-stock case offers "Add to Wishlist" for the product as a whole, before any variant is selectable.

## Backend work

### Cart identity resolution

One middleware/service resolves the acting cart for every cart request:

1. If the `customer` guard has a signed-in user (`$request->user('customer')`) → use that customer's `ACTIVE` cart, creating it if absent.
2. Else if a valid `cart_token` cookie maps to an `ACTIVE` anonymous cart → use it.
3. Else → create an anonymous cart, issue a new `cart_token`.

`cart_token` is a 256-bit random value stored **hashed**, set as an `httpOnly`, `secure`, `sameSite=lax`, Laravel-encrypted cookie with a 30-day expiry (`cookie()->queue(...)`). `lax` rather than `strict` because a customer may arrive from an external link and should keep their cart. The token is a bearer credential for a cart containing no personal data — no name, phone, or address is ever attached to a cart.

Cart routes are **unauthenticated by design** (§2.9.1 step 1: products are added to the cart without logging in). No route here requires a sign-in. They live in the `web` middleware group, so CSRF applies to every write.

### Routes

The `/cart` page is a Blade view; the JSON routes below are called by Alpine.js from the cart page, the product page and the header badge (and fall back to form posts that redirect back).

| Method | Path | Auth | Limiter |
| --- | --- | --- | --- |
| `GET` | `/api/cart` | optional | `public-ceiling` |
| `POST` | `/api/cart/items` | optional | `public-ceiling` |
| `PATCH` | `/api/cart/items/{variantId}` | optional | `public-ceiling` |
| `DELETE` | `/api/cart/items/{variantId}` | optional | `public-ceiling` |
| `DELETE` | `/api/cart` | optional | `public-ceiling` |
| `GET` | `/cart` (Blade page) | optional | `public-ceiling` |
| `GET` | `/account/wishlist` (Blade page) | customer | `auth-ceiling` |
| `POST` | `/account/wishlist` | customer | `auth-ceiling` |
| `DELETE` | `/account/wishlist/{productId}` | customer | `auth-ceiling` |

### Form Requests and response shape

```text
CartLine (array shape)
  variantId, productSlug, productName,
  variantLabel        e.g. "Black / M", built from attribute values
  image               { url, altText } | null
  unitPrice           from the catalogue, at read time (decimal string)
  quantity
  lineTotal           unitPrice × quantity, computed server-side with BigDecimal
  availability        AVAILABLE | OUT_OF_STOCK | UNAVAILABLE
  availableQuantity   only when it is below the requested quantity, else null

CartResponse  { lines: CartLine[], itemCount (sum of quantities — drives the header badge),
                merchandiseSubtotal (sum of lineTotal — server-computed, pre-discount),
                hasUnavailableLines, currency: "BDT" }

AddCartItemRequest     variant_id: required|uuid, quantity: required|integer|between:1,99   — no price field, ever
UpdateCartItemRequest  quantity: required|integer|between:1,99   — 0 is rejected; use DELETE
```

`AddCartItemRequest` carrying no price or total is the API-shape expression of §8.15a's rule that the client sends "product/variant IDs and quantities — not client-computed prices or totals." A request containing a `price` or `lineTotal` field is rejected by `BaseFormRequest`'s unknown-field rule rather than ignored, so a tampering attempt fails loudly (§11.6).

### Cart pricing service

```php
// App\Services\Cart\CartPricingService
public function resolveCartForPricing(string $cartId): PricedCart;
// PricedCart: lines[] { variant_id, product_id, category_id, quantity, unit_price, line_total },
//             merchandise_subtotal, unavailable[] { variant_id, reason: OUT_OF_STOCK|UNAVAILABLE, available }
```

This is the **single** function that turns a cart into priced lines. It:

- Joins `cart_items` → `product_variants` → `products` → `categories` in one query (no N+1, per `database` skill §6).
- Uses `product_variants.price` when set, otherwise `products.base_price` — the same precedence spec 05 defines and spec 11 must not re-derive.
- Ignores `compare_at_price` entirely, since spec 05 fixes it as presentational only.
- Marks a line `UNAVAILABLE` when the product or variant is inactive or the category is inactive (matching spec 07's `visibleOnStorefront()` scope), and `OUT_OF_STOCK` when `stock_quantity < quantity`.
- Returns `categoryId` and `productId` because spec 10's coupon eligibility (§8.12) needs them and spec 11's order lines need them — so eligibility is computed from the same priced lines the order is built from, never from a second lookup that could disagree.

Spec 10 (`POST /api/coupons/validate`) and spec 11 (order creation) both call this function. That is the mechanism by which §8.14's "recalculates the entire pricing chain from current data on every apply/validate and again at order creation" is guaranteed to use identical inputs at both points.

### Cart operations

**Add** — inside `DB::transaction()`: validate the variant exists, is active, and its product and category are active; upsert the line (`INSERT ... ON DUPLICATE KEY UPDATE quantity = LEAST(quantity + VALUES(quantity), 99)` on the `(cart_id, product_variant_id)` unique key, via `DB::statement` with bindings or `CartItem::upsert()`), capped at 99; touch `last_activity_at`; return the recomputed cart.

Adding an out-of-stock item is **allowed** and the line is flagged `OUT_OF_STOCK`. Nothing is reserved — §5.1 puts the decrement at `CONFIRMED`, so a cart holds no inventory claim. Checkout (spec 11) is where an unavailable line blocks the order. The UI discourages it; the data model does not forbid it, because stock can change while the cart sits.

**Update quantity** — replace, not increment; quantity 0 rejected with `VALIDATION_ERROR`.

**Merge on login** (called by spec 08's login and registration handlers, inside their transaction):

```text
mergeAnonymousCart(anonymousCartId, customerId):
  for each line in the anonymous cart:
    upsert into the customer's ACTIVE cart, summing quantities (capped at 99)
  mark the anonymous cart ABANDONED, clear its token_hash
  clear the cart_token cookie (cookie()->forget('cart_token'))
```

Summing rather than replacing is the choice least likely to lose something the customer deliberately added on either device. The customer's own cart survives; the anonymous one is absorbed.

### Wishlist

Registered customers only (`auth:customer`). Add is idempotent via the unique constraint. The list returns `PublicProductSummary` objects from spec 07's mapper, so a wishlisted product that goes inactive simply disappears from the list rather than rendering a dead card.

### Cleanup

An Artisan command (`php artisan carts:prune`, scheduled daily by the cron-driven scheduler) marks anonymous `ACTIVE` carts untouched for more than 30 days as `ABANDONED` and deletes those older than 90 days. §11.4's "no synchronous heavy work in the request path" means this never runs inside a request.

### Error cases

| Case | Status | `code` |
| --- | --- | --- |
| Variant not found / inactive / product or category inactive | 404 | `NOT_FOUND` (never reveals that a hidden product exists) |
| Quantity out of range | 400 | `VALIDATION_ERROR` |
| Request body carries a price/total field | 400 | `VALIDATION_ERROR` |
| Cart token invalid or expired | 200 | a fresh empty cart with a new token — never an error the customer must resolve |
| Item not in cart on update/delete | 404 | `NOT_FOUND` |
| Wishlist add without a session | 401 | `UNAUTHORIZED` |

## Frontend work

- **Cart badge** in the header (spec 07's shell) driven by `itemCount` from `GET /api/cart`. 12×12px, `#DC143C`, white 10px text, top-right of the cart icon (`design`: Mobile Header).
- **`/cart`** (`design`: Shopping Cart):
  - Header "Cart"; item rows with an 80×80px image, name (14px, 1 line), price (14px `#DC143C`), a `+`/`−` quantity control with the number between, and a remove action. 1px `#E5E7EB` dividers.
  - A **sticky summary** at the bottom: subtotal label (14px gray) and amount (16px bold), a placeholder row for shipping that spec 11 fills, then a full-width 48px red Checkout button and a full-width 44px outline Continue Shopping button.
  - The summary renders **only** values from `CartResponse`. Alpine.js never sums line totals in the browser — per the `frontend` skill §2, a client-computed authoritative total is a defect even when it happens to match.
  - Unavailable/out-of-stock lines are visibly flagged with an explanatory message and the Checkout button is disabled while `hasUnavailableLines` is true. This is UX; spec 11's backend re-check is the actual gate.
  - States: empty ("Your cart is empty" plus a Continue Shopping action), error (message + retry), success; quantity changes show a pending state on the affected row while the JSON call runs.
- **Add to cart** from the product detail page (spec 07) requires a complete variant selection; the button shows a pending state and then a confirmation, with the badge updating from the response.
- **Wishlist action on `<x-product-card>`** (§13.9) — for a signed-out visitor it routes to login with a return path rather than silently failing, and never blocks browsing.
- **`/account/wishlist`** — an `<x-product-grid>` of `<x-product-card>`s (the same component from spec 07, per §13.9), with an empty state.
- **`AddToCart` / `InitiateCheckout` attach points** are marked in the Blade/Alpine.js code for spec 18, which owns event firing and `event_id` generation.
- Touch targets ≥44px; quantity controls 44×44px; no hover-only affordances; mobile-first at 375px.

## Security requirements

- **The client never supplies a price.** Form Requests contain no price, subtotal, or total field, and the unknown-field rule rejects one if sent. All money in `CartResponse` is computed server-side from the catalogue (§8.16, `security` skill §5, `frontend` skill §2).
- **Cart identity is a server-issued, httpOnly, encrypted-in-transit, hashed-at-rest token** — not a client-readable id and not a customer id, so guessing or crafting a token cannot reach another cart. Only the hash is stored, so a database read does not yield usable tokens.
- **No PII in a cart.** Names, phones, and addresses are collected at checkout (§2.9.2), never attached to a cart — so an anonymous cart token, if leaked, exposes only a list of products.
- **A customer's cart is reachable only via their session**, never by a client-supplied `cartId`; no endpoint accepts a cart identifier as a parameter.
- **Hidden products stay hidden** — adding an inactive product's variant returns `404`, identical to a nonexistent one, so the cart cannot be used to probe unreleased catalogue entries (the same rule spec 07 applies).
- **No inventory is reserved**, so cart manipulation cannot be used to deny stock to other customers — a direct consequence of §5.1's decrement-at-`CONFIRMED` rule.
- **Rate limiting** — cart routes fall under the public per-IP ceiling (§11.3); wishlist routes under the authenticated ceiling.
- **Validation** — Form Requests on every route; `variant_id` must be a UUID; quantity bounded 1–99 (§11.6, §11.4).
- Cart responses are `Cache-Control: no-store` — they are per-visitor and must never enter a shared cache.

## Data integrity / idempotency

- **One line per variant** — `UNIQUE (cart_id, product_variant_id)` plus an upsert means a double-clicked "Add to cart" increments a single row rather than creating two lines. This is the cart-level analogue of the idempotency §3.1 requires at order placement; it does not replace it.
- **One active cart per customer** — the generated-column unique index makes merge deterministic and prevents a customer accumulating parallel carts across devices.
- **Quantity bounds are a database `CHECK`**, so no application path can store 0 or a negative quantity.
- **Merge is atomic** — it runs inside the login transaction, so a failure leaves the anonymous cart intact and re-mergeable rather than half-absorbed.
- **Wishlist add is idempotent** by unique constraint.
- **No price snapshot in the cart** means a cart can never present a stale price as authoritative; every read reflects the catalogue at that instant, and spec 11 recomputes again at order creation (§3, §8.15b).
- **`converted_order_id` and `CONVERTED` status** (set by spec 11) give order creation a place to mark the cart consumed, so a second submission of the same checkout finds an already-converted cart rather than silently re-ordering.

## Acceptance criteria

1. `GET /api/cart` with no cookie returns an empty cart and sets an httpOnly `cart_token`; the raw token value does not appear in any database column (only its hash).
2. `POST /api/cart/items` with `{variantId, quantity: 2}` returns a cart whose `merchandiseSubtotal` equals the catalogue price × 2 — and changing the variant's price in the back-office changes the next `GET /api/cart` response with no cart write.
3. `POST /api/cart/items` with `variant_id`, `quantity=1` and `unit_price=1` returns `400 VALIDATION_ERROR` naming `unit_price`.
4. Adding the same variant twice yields one line with quantity 2, not two lines.
5. `PATCH /api/cart/items/{variantId}` with `quantity=0` returns `400`; `DELETE` removes the line.
6. Quantity 100 is rejected; direct SQL insert of quantity 0 is rejected by the `CHECK`.
7. Adding a variant of an `INACTIVE` product returns `404`, identical to a nonexistent variant id.
8. Adding an out-of-stock variant succeeds, the line reports `availability: 'OUT_OF_STOCK'`, `hasUnavailableLines` is true, and `product_variants.stock_quantity` is unchanged — nothing is reserved.
9. A guest builds a cart, then registers or logs in: the anonymous lines appear in the account cart with quantities summed, the anonymous cart is `ABANDONED`, and the `cart_token` cookie is cleared.
10. A logged-in customer's cart is identical across two browsers.
11. No cart route accepts a cart id parameter (verified by inspecting `Route::getRoutes()`).
12. A tampered `cart_token` yields a fresh empty cart, not another customer's cart and not an error page.
13. `resolveCartForPricing()` returns `product_id` and `category_id` per line, and its `merchandise_subtotal` equals `GET /api/cart`'s — one function, one answer.
14. `POST /account/wishlist` twice for the same product leaves one row; without a session it returns `401` (or redirects to `/auth/login`).
15. A wishlisted product set to `INACTIVE` disappears from `/account/wishlist`.
16. Cart responses carry `Cache-Control: no-store`.
17. The cart page at 375px shows 80×80px images, 44×44px quantity controls, a sticky summary, and no horizontal scroll; at 320px nothing overflows.
18. The cart page's displayed subtotal is byte-identical to `merchandiseSubtotal` from the API, and no JavaScript in the page sums line totals (verified by inspecting the component).

## Tests required

Per the `test` skill: cart pricing feeds directly into §3's coupon/price-integrity area, which the skill ranks as high-risk, so the price-source tests below are not "standard CRUD coverage."

1. **Client-supplied prices are rejected, not ignored** (§8.16, §8.15a) — a request carrying `unitPrice`/`lineTotal`/`subtotal` returns 400. This is the precursor to spec 10's and 11's price-manipulation defences.
2. **Prices always come from the catalogue** (§8.14) — change a variant price between two cart reads and assert the second reflects it with no cart mutation; assert no price column exists on `cart_items`.
3. **Variant price precedence** — a variant with its own `price` uses it; one without falls back to `products.base_price`. Spec 11 must produce the same number, so it is pinned here.
4. **Subtotal is server-computed** — tamper with nothing and assert `merchandiseSubtotal` equals the sum of catalogue-derived line totals, including a decimal case that would round badly in floating point (`decimal(12,2)` and `BigDecimal` end to end).
5. **One line per variant** — concurrent double add yields one row with summed quantity.
6. **Quantity bounds** — application and database both reject 0 and >99.
7. **Hidden products are unreachable and indistinguishable** — inactive product/variant/category each return 404 identical to a nonexistent id (§5.1, spec 07's visibility rule).
8. **Out-of-stock add reserves nothing** (§5.1) — stock unchanged after adding; the line is flagged. This guards the decrement-at-`CONFIRMED` rule against a future "reserve at add" refactor.
9. **Anonymous cart isolation** — two tokens never see each other's carts; a forged token yields an empty cart.
10. **Merge on login** (§2.9.1, §2) — guest cart + account cart merge with summed quantities, atomically; a forced failure mid-merge leaves the anonymous cart intact.
11. **One active cart per customer** — concurrent cart creation for one customer yields one row.
12. **`resolveCartForPricing()` agrees with `GET /api/cart`** — the same cart yields the same subtotal through both paths, and the resolver returns the `product_id`/`category_id` that spec 10's eligibility check needs.
13. **Wishlist idempotency and auth** — duplicate add is a no-op; unauthenticated add is 401.
14. **No PII on a cart** — asserting the cart tables carry no name/phone/address column, so a leaked cart token exposes nothing personal.

### Test Organization

**Directory:** `tests/spec-09-cart-wishlist/` (Pest; `<testsuite name="spec09">` in `phpunit.xml`)

Test files organized by feature:
- `CartOperationsTest.php` — Core cart CRUD and pricing (tests 1-12)
- `CartMergeTest.php` — Anonymous-to-account merge (test 10)
- `WishlistTest.php` — Wishlist operations (test 13)
- `CartSecurityTest.php` — PII isolation and validation (test 14)

**Run tests:**
```bash
php artisan test --testsuite=spec09
```

### Test Coverage Gaps Addressed

- **Concurrent double-add** — Verifies `UNIQUE (cart_id, product_variant_id)` constraint enforces one line
- **Quantity constraints** — Both application validation (1–99) and database `CHECK` constraint tested
- **Price precedence** — Variant price override tested against `products.base_price` fallback
- **Server-computed totals** — No browser-side sums; all assertions read from `CartResponse` only
- **Merge atomicity** — Transaction rollback verified if merge fails mid-operation
- **Owner rule without a CHECK** — `CartService` refuses a cart with neither `customer_id` nor `token_hash`

## Quick Start (Developer Reference)

### What's in Spec 09

- `carts`, `cart_items`, `wishlist_items` schema (Laravel migration)
- Cart JSON routes: GET, POST, PATCH, DELETE — all compute prices server-side; `/cart` Blade page
- Wishlist routes — registered customers only
- Cart merge on login/registration
- `CartPricingService::resolveCartForPricing()` for specs 10 & 11

**Key principle:** The cart never carries a price the client supplied. All money is joined from the catalogue on every read.

### Running the Code

```bash
php artisan migrate                       # Apply schema changes
php artisan test --testsuite=spec09       # Run the cart/wishlist tests
npm run dev                               # Local Vite build of CSS/JS (development only)
php artisan serve                         # Local PHP server; visit /cart, /account/wishlist, product pages
```

### Testing Checklist

- [ ] `GET /api/cart` with no cookie returns empty cart + sets `httpOnly` cookie
- [ ] `POST /api/cart/items` with `variant_id`, `quantity=2` uses catalogue price (not client-supplied)
- [ ] Adding same variant twice yields one line with quantity 2
- [ ] Adding a variant with a `unit_price` field returns 400 (price tampering rejected)
- [ ] Variant price changes are reflected on next `GET /api/cart` with no cart write
- [ ] Out-of-stock variant adds successfully but flags `availability: OUT_OF_STOCK` — stock unchanged
- [ ] Inactive product/variant/category return 404 (identical to nonexistent id — no probing)
- [ ] Guest cart + login = anonymous lines merge into account, anonymous cart marked `ABANDONED`
- [ ] Wishlist requires session; unauthenticated POST returns 401
- [ ] Cart response carries `Cache-Control: no-store`

### Schema Reference

**`carts` table**
- `id` (char(36), PK)
- `customer_id` (char(36), nullable) — NULL for anonymous
- `token_hash` (char(64), nullable) — SHA-256 of httpOnly cookie
- `status` ('ACTIVE' | 'CONVERTED' | 'ABANDONED')
- `converted_order_id` (char(36), nullable) — Set by spec 11
- `active_customer_id` (generated) — unique, one active cart per customer

**`cart_items` table**
- `id` (char(36), PK)
- `cart_id` (char(36), FK)
- `product_variant_id` (char(36), FK)
- `quantity` (1–99, CHECK constraint)
- **No price column** — This is intentional; prices join from `product_variants` at read time

**`wishlist_items` table**
- `id` (char(36), PK)
- `customer_id` (char(36), FK)
- `product_id` (char(36), FK) — Note: products, not variants
- `UNIQUE (customer_id, product_id)` — Idempotent add

### Key Files

```
laravel/
├── database/migrations/2026_12_01_000700_create_cart_wishlist_tables.php
├── app/Services/Cart/
│   ├── CartService.php          (add, update, delete, merge, owner rule)
│   └── CartPricingService.php   (resolveCartForPricing — used by specs 10 & 11)
├── app/Http/Controllers/Api/CartController.php   (GET/POST/PATCH/DELETE /api/cart/*)
├── app/Http/Controllers/Storefront/CartPageController.php
├── app/Http/Controllers/Account/WishlistController.php
├── resources/views/storefront/cart.blade.php
├── resources/views/components/cart-line.blade.php, cart-summary.blade.php
├── resources/views/account/wishlist.blade.php
└── tests/spec-09-cart-wishlist/
```

### Environment

No special env vars needed; cart uses the same session, cookies and database as the rest of the app.

## Open questions / assumptions

1. **Cart persistence mechanism.** No PRD specifies where a guest cart lives. *Assumption:* a server-side cart keyed by an httpOnly cookie, rather than browser `localStorage`. Three PRD rules push this way: the server must receive current cart contents for coupon validation, must re-read cart contents at order creation, and must not trust client-submitted cart economics (§8.15a, §3, §8.16). A `localStorage` cart would have to be uploaded wholesale at checkout, making the client the source of cart truth.
2. **Guest wishlist.** §2 lists "add products to a wishlist" among customer capabilities without stating whether a guest can. §12.3 shows "Add to Wishlist" on an out-of-stock product page, which a guest can reach. *Assumption:* wishlist requires an account (it is inherently a saved-for-later list tied to a person), and a signed-out visitor tapping it is routed to login with a return path — never blocked from browsing, never prompted during checkout. **Flagged as genuinely ambiguous**; if guest wishlists are wanted, they attach to the same `cart_token` identity with no schema change beyond a nullable `cart_id`.
3. **Cart lifetime.** Not specified. *Assumption:* 30-day cookie, 30-day inactivity to `ABANDONED`, 90-day deletion, all env-configurable.
4. **Maximum quantity per line.** Not specified. *Assumption:* 99, both as a sanity bound and to keep a single order's stock impact reasonable.
5. **Merge strategy.** §2.9.8 covers merging *order history* on account claim but says nothing about carts. *Assumption:* sum quantities rather than replace, as the least destructive choice.
6. **Shipping fee.** Deliberately absent from `CartResponse` here. No PRD defines how shipping is computed (flagged in spec 05 Open questions 3 and again in spec 11); the cart shows merchandise subtotal only, and spec 11 introduces the shipping line once that rule is decided. §8.14c is clear that whatever it is, the coupon discount never reduces it.
