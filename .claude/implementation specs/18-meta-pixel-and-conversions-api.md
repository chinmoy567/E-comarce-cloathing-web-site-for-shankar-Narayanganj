# 18 — Meta Pixel and Conversions API (CAPI)

## Goal

After this slice the seven tracked events flow to Meta through both channels — the Pixel in the customer's browser (loaded by the Blade layout) and the Conversions API from the Laravel application — sharing one `event_id` per logical occurrence so Meta deduplicates them. `Purchase` fires exactly once per order, on the transition into `CONFIRMED` and nowhere else, carrying the coupon-discounted final total. Customer identifiers are hashed before they leave the platform, payment proof and secrets never leave at all, and a Meta outage can never block, delay, or roll back a customer action.

## Requirement references

- `08-analytics-meta.md` §6.1 — both Meta Pixel (client-side, loaded by the Blade layout) and Conversions API (server-side, Laravel); both channels send the same event set so data is not lost to browser tracking prevention, while the backend copy carries authoritative order data.
- `08-analytics-meta.md` §6.2 — the tracked events: `PageView`, `ViewContent`, `Search`, `AddToCart`, `InitiateCheckout`, `AddPaymentInfo`, `Purchase`.
- `08-analytics-meta.md` §6.3 — **`Purchase` must not fire at order submission**; it fires when the order transitions to `CONFIRMED` (after bKash verification, or after COD confirmation); **the order-status transition handler that moves an order to `CONFIRMED` is the single place responsible for triggering it**, on both channels; exactly once, only on the write that actually sets `orderStatus` to `CONFIRMED` — never on a "payment verified" state that has not also set the order status; **no reversal or refund event** is sent if the order is later cancelled or returned.
- `08-analytics-meta.md` §6.4 — every event sent to both channels must carry the **same `event_id`**, generated once per logical event occurrence and shared between the Pixel call and the corresponding CAPI call; without it, events are double-counted.
- `08-analytics-meta.md` §6.5 — the data to include per event: product ID/SKU, name, category, variant, quantity, value (reflecting any coupon discount), **currency always `BDT`**, and Meta's content schema fields; customer-identifying fields limited to **hashed** values Meta expects, never plain text, applied identically to guest orders.
- `08-analytics-meta.md` §6.6 — never send passwords or hashes, OTPs, authentication/session tokens, bKash Transaction IDs, or payment screenshots/proof.
- `08-analytics-meta.md` §6.7 — Pixel ID and CAPI access token in environment variables, never hard-coded; the Pixel ID may be exposed to the frontend, but **the CAPI access token must never be** — CAPI calls are made only from the Laravel application on the server.
- `08-analytics-meta.md` §6.8 — a failure to send must **never block, delay, fail, or roll back** the underlying customer action; failed sends are logged for visibility but must not be retried in a way that risks duplicate order side-effects.
- `08-analytics-meta.md` §6.9 — extend an existing analytics utility rather than creating a parallel system; frontend and backend share a single source of truth for event names, parameter shapes, and `event_id` generation.
- `10-coupon-discount.md` §8.31 — `InitiateCheckout`/`AddPaymentInfo` reflect the current server-computed total including any discount; `Purchase` uses the final discounted total; **no new event type is introduced for coupon application**.
- `13-homepage-cms.md` §13.16 — homepage load fires `PageView`; clicking into a product fires `ViewContent` on the product page; the homepage fires **no second, competing content-view event**; no new taxonomy.
- `07-order-state-machine.md` §5.21.9 — the `CONFIRMED` transition and its actors.
- `11-security-hardening.md` §11.5 (CSP), §11.6 (validation), §11.9 (secrets).
- Skills: `backend` §8, `security` §7, `frontend` §2, `test` §5.

## Depends on

- **01** — API conventions, env loading, logger.
- **04** — `SafeHttp`, the CSP (which must allow `connect.facebook.net`), limiters.
- **07** — product pages and search (`ViewContent`, `Search`).
- **09** — cart (`AddToCart`).
- **11** — checkout (`InitiateCheckout`, `AddPaymentInfo`) and order totals.
- **12** — the `order.confirmed` domain event emitted post-commit on the `CONFIRMED` write.

## Scope

**In scope**

- A shared event contract module (names, parameter shapes, `event_id` generation) imported by both frontend and backend — §6.9's single source of truth.
- Frontend Pixel initialization and event firing.
- Backend CAPI client and the seven event senders.
- `event_id` allocation and propagation, including across the server-driven `Purchase`.
- SHA-256 hashing of customer identifiers per Meta's normalization rules.
- The `Purchase` subscriber on spec 12's `order.confirmed` event.
- A failure-isolated send path with logging and no unsafe retry.
- `meta_event_log` for observability and duplicate detection.

**Out of scope / deferred**

- Reversal/refund events — §6.3 explicitly scopes them out of v1.
- Any new event type, including a coupon-application event — §8.31 and §13.16 both forbid one.
- Consent management / cookie banner — no PRD requires one. See Open questions 4.
- Any other analytics provider — none is specified anywhere.

## Database changes

Migration file: `database/migrations/2026_12_01_001600_create_meta_event_log_table.php` (the implemented schema adds `meta_pixels` and a per-pixel Purchase uniqueness — see spec 23 §4.2)

### `meta_event_log`

| Column | Type | Null | Default | Notes |
| --- | --- | --- | --- | --- |
| `id` | `char(36)` | NOT NULL | UUID | PK |
| `event_id` | `varchar(255)` | NOT NULL | — | The shared deduplication id (§6.4) |
| `event_name` | `varchar(255)` | NOT NULL | — | One of the seven (§6.2) |
| `order_id` | `char(36)` | NULL | — | FK → `orders(id)` ON DELETE SET NULL; set for `Purchase` |
| `channel` | `varchar(255)` | NOT NULL | — | `CAPI` (the backend records only its own sends) |
| `status` | `varchar(16)` | NOT NULL | — | `SENT` \| `FAILED` \| `SKIPPED` |
| `http_status` | `int` | NULL | — | |
| `error_message` | `text` | NULL | — | Redacted |
| `value_amount` | `decimal(12,2)` | NULL | — | For reconciliation against order totals |
| `sent_at` | `datetime(6)` | NOT NULL | `CURRENT_TIMESTAMP(6)` | |

- **`CREATE UNIQUE INDEX ON meta_event_log (event_name, order_id) WHERE event_name = 'Purchase' AND order_id IS NOT NULL;`** — a database-level guarantee that a second `Purchase` for the same order cannot be recorded, backing §6.3's "fires exactly once."
- Index on `event_id`.

No event payload is stored. Payloads contain hashed customer identifiers and order values; §6.6's prohibitions and the `database` skill §4's PII rule both argue for storing outcomes rather than bodies.

## Backend work

### The shared event contract (§6.9)

`App\Enums\MetaEvent` (PHP backed enum) plus a small `App\Support\MetaEventContract` class are the single source; the storefront layout exports the same names and currency to the browser as `window.FRABRILIKE_META` (`@js(MetaEvent::forBrowser())`), so names and shapes cannot drift between server and browser:

```php
enum MetaEvent: string {
    case PAGE_VIEW = 'PageView';
    case VIEW_CONTENT = 'ViewContent';
    case SEARCH = 'Search';
    case ADD_TO_CART = 'AddToCart';
    case INITIATE_CHECKOUT = 'InitiateCheckout';
    case ADD_PAYMENT_INFO = 'AddPaymentInfo';
    case PURCHASE = 'Purchase';
}

final class MetaEventContract {
    public const CURRENCY = 'BDT';                 // §6.5 — always BDT
    // Payload keys (array shape): event_name, event_id (§6.4 — shared by both channels),
    // event_time (unix seconds), content_type ('product'), content_ids, contents
    // ([{id, quantity, item_price}]), content_name, content_category, search_string,
    // num_items, value, currency.
    public static function newEventId(): string { return (string) Str::uuid(); }   // UUID v4 — same strategy as the browser's crypto.randomUUID()
}
```

§6.9 requires frontend and backend to "share a single source of truth for event names, parameter shapes, and `event_id` generation strategy," so the enum and contract class are the only place any of the three is defined (the browser receives them, it does not redefine them). Neither side hardcodes an event name string.

### The CAPI client

`App\Services\Meta\MetaCapiClient` — the only class that reads the CAPI access token (per pixel, decrypted from `meta_pixels` through Laravel's `encrypted` cast, or `META_CAPI_ACCESS_TOKEN` as the fallback).

```php
public function sendEvent(array $payload, MetaUserData $user, ?string $orderId = null): void;
```

- Posts to the Graph API endpoint for the configured Pixel ID through `SafeHttp` with a short `timeout(3)`.
- **Never throws to its caller.** Every failure is caught, logged with the `event_id`, and recorded as `FAILED` in `meta_event_log`. §6.8 requires that a Meta failure "never block, delay, fail, or roll back the underlying customer action."
- **No automatic retry.** §6.8 permits logging but warns against retrying "in a way that risks duplicate order side-effects"; since a timeout may mean Meta accepted the event, a blind retry would double-count. One attempt, recorded. The queued job that calls it (`App\Jobs\SendMetaEvent`) sets `public $tries = 1;`, overriding the scheduler's global `--tries`, so the database queue never re-runs a send.
- When `META_PIXEL_ID` or the access token is unset, the client records `SKIPPED` and returns — the platform runs fine without Meta configured.

### `MetaUserData` — hashing (§6.5, §6.6)

```php
final readonly class MetaUserData {
    public function __construct(
        public ?string $em = null,   // SHA-256 of the lowercased, trimmed email
        public ?string $ph = null,   // SHA-256 of the digits-only phone in international form
        public ?string $fn = null,   // SHA-256 of the lowercased first name
        public ?string $ln = null,   // SHA-256 of the lowercased last name
        public ?string $clientIpAddress = null,
        public ?string $clientUserAgent = null,
        public ?string $fbp = null, public ?string $fbc = null,   // Meta's own browser cookies, forwarded as-is
    ) {}
}
```

Normalization follows Meta's documented rules (lowercase, trim, digits-only phone with country code) before hashing, because an unnormalized hash simply fails to match and silently degrades attribution. **No field is ever sent in plain text** (§6.5).

§6.5 states this "applies the same way to guest orders… with no separate handling required because Purchase firing and event data both key off the order record, not off whether an account exists." The builder therefore reads the **order's** contact fields, never a session, so guest and registered orders produce identical shapes with one code path.

**Never included, at any layer** (§6.6): passwords or hashes, OTPs, session or auth tokens, bKash Transaction IDs, payment screenshots or any proof reference. The `MetaUserData` class has no property capable of carrying them, and the payload builders read from an allowlisted projection of the order — so omission is structural, not a matter of remembering.

### The `Purchase` subscriber (§6.3)

Listens for spec 12's `App\Events\OrderConfirmed`, which spec 12 dispatches **only** on the write that sets `order_status = 'CONFIRMED'`, with `ShouldDispatchAfterCommit` so it is handled only **after** the transaction commits. The listener claims the `meta_event_log` row and dispatches `SendMetaEvent` onto the database queue (sent by the next cron-driven `queue:work` run, normally within a minute).

```text
OrderConfirmed { orderId } →
  load the order (total, items, contact fields)
  event_id = 'purchase:' + orderId          // deterministic — see below
  insert meta_event_log (Purchase, orderId) // unique index rejects a second
  → duplicate key (MySQL 1062): skip, already claimed
  → otherwise: dispatch SendMetaEvent(Purchase, …)  // $tries = 1
  return the event_id to the frontend for the Pixel copy
```

Three properties this gives, each mapping to a PRD rule:

- **Exactly once** (§6.3) — the unique index on the generated `purchase_once_key` column (Purchase + order + pixel, spec 23 §4.2) makes a second send impossible even if the event were somehow emitted twice. Combined with spec 12's guarantee that `CONFIRMED` is reachable only once per order, the event fires once per order, period.
- **Only on the `CONFIRMED` write** (§6.3) — the subscriber is attached to the order transition alone. Verifying a payment (`PAID_VERIFIED`) emits nothing. §6.3 is explicit: "never on a 'payment verified' state that has not yet also set the order status to `CONFIRMED`," and whether the admin performs one combined action or two sequential ones (spec 13 implements two), `Purchase` fires exactly once because only the order write triggers it.
- **Never blocks the order** (§6.8) — the listener runs post-commit and the send runs in a queued job; a throw inside either cannot roll back a confirmation. Spec 12 asserts this independently.

**`event_id` for `Purchase` is deterministic** (`purchase:<orderId>`) rather than random. `Purchase` is server-initiated, and the Pixel copy must carry the same id (§6.4) even though the browser was not involved in the confirmation. A deterministic id lets any later Pixel firing — for instance, if the customer views their order and the page reports a newly-confirmed purchase — reuse the exact same value. Every other event is browser-initiated and uses a random `newEventId()` passed to the backend.

**No reversal event** (§6.3) — no subscriber exists for `CANCELLED` or `RETURNED`.

**Value is the discounted total** (§6.3, §8.31, §8.15c) — `orders.total_amount`, never the pre-discount subtotal.

### Server-side event ingestion

`POST /api/analytics/event` — public (same-origin, `web` group so CSRF applies), `throttle:public-ceiling`, called by the browser so that browser-initiated events reach CAPI with the **same** `event_id` the Pixel used (§6.4).

```text
AnalyticsEventRequest (Form Request)
  event_name   required|in:<every MetaEvent except Purchase>   — Purchase is server-initiated only
  event_id     required|uuid                                    — generated by the browser, shared with the Pixel
  event_source_url required|url
  payload      array: content_ids?, contents? (ids and quantities only), search_string?
```

The endpoint **recomputes every monetary value server-side** rather than accepting one. §8.31 requires `InitiateCheckout` and `AddPaymentInfo` to "reflect the current server-computed total at the time of firing… rather than a client-computed figure" (§8.16 forbids trusting client economics generally). The client sends ids and quantities; the server resolves the cart (spec 09) and computes the value. Rejecting `Purchase` here is what keeps the §6.3 timing rule unforgeable — a client cannot fire a purchase at submission time.

### Failure isolation (§6.8)

Every call site wraps the send in a fire-and-forget that cannot affect the request:

```php
OrderConfirmed::dispatch($order->id);   // listener + queued job; nothing awaits Meta
// browser-initiated events: the controller dispatches SendMetaEvent and returns 202 immediately
```

No order, payment, cart, or checkout code path awaits a Meta call, and no such call participates in a database transaction.

### Contract additions (decided — resolve the frontend gaps)

- **Deterministic `Purchase` id uses the Order Number, not the internal id**: `event_id = 'purchase:' + order_number`. This replaces `'purchase:' + orderId` above, so the id can be returned to the customer without exposing an internal identifier, and the `meta_event_log` unique index is unchanged. Customer-facing order payloads (spec 15's guest lookup and customer detail) return `purchaseEventId` (non-null once the order has reached `CONFIRMED`).
- **`AnalyticsEventRequest` is extended** (all optional, unknown keys rejected):

```text
payload: {
  contentIds?: string[];
  contents?: Array<{ id: string; quantity: number }>;   // ids and integer quantities only; a price/value key → 400
  searchString?: string;
};
fbp?: string; fbc?: string;                              // forwarded from the browser's _fbp/_fbc cookies; ≤ 256 chars, Meta cookie format
```

  The server uses `fbp`/`fbc` in `user_data`. Because the storefront and the API now share one origin, it reads the first-party `_fbp`/`_fbc` cookies directly (listed in `EncryptCookies::$except`, since Meta sets them unencrypted); the body fields remain accepted as a fallback.
- **Checkout values**: the Pixel copy of `InitiateCheckout`/`AddPaymentInfo` takes `value` from `CheckoutPricing.totalAmount` (the response of `POST /api/checkout/validate`, defined in spec 21). The CAPI copy is still recomputed server-side. If no pricing response exists yet, the Pixel copy omits `value`/`currency`.
- **CSP requirement for spec 04's policy**: `script-src https://connect.facebook.net`; `connect-src https://www.facebook.com`; `img-src https://www.facebook.com`. Without the last two the Pixel's beacon is silently blocked.

## Frontend work

### Pixel initialization (§6.1, §6.7)

- The Pixel ID(s) — public by necessity, since the Pixel script needs them (§6.7 confirms the ID "is not secret and may be exposed to the frontend"). Rendered into the page by `<x-meta-pixel>` from the enabled pixels (or `META_PIXEL_ID`).
- The script loads from `connect.facebook.net`, which spec 04's CSP `script-src` already allows.
- When no pixel is enabled or configured, the Pixel is not loaded and the site works normally.
- **The CAPI access token appears nowhere in the browser** — not in any view, `@js()` payload, Vite env variable, or compiled asset (§6.7).

### The shared client utility (§6.9)

`resources/js/analytics.js` — one module, the only place browser analytics calls are made (§6.9):

```js
export function track(eventName, payload) {
  const eventId = crypto.randomUUID();                       // same UUID v4 strategy as the server
  window.fbq?.('track', eventName, params, { eventID: eventId });   // Pixel copy
  postToServer({ eventName, eventId, ... });                 // CAPI copy, same id, fire-and-forget
}
```

One call produces both copies with one `event_id` — §6.4's requirement satisfied by construction, since no call site can fire one channel without the other.

### Event placement (§6.2, §13.16)

| Event | Where |
| --- | --- |
| `PageView` | Storefront layout, on every page load, including the homepage (§13.16) |
| `ViewContent` | Product detail page (spec 07) — and **only** there; the homepage fires no competing content-view event (§13.16) |
| `Search` | Search results page (spec 07), with the query string |
| `AddToCart` | Add-to-cart success in spec 09 |
| `InitiateCheckout` | Entering checkout step 1 (spec 11) |
| `AddPaymentInfo` | Payment method selected / payment information submitted (spec 11, §6.2) |
| `Purchase` | **Never fired by client action.** The Pixel copy fires only when the backend reports a confirmed order with its `event_id` |

The attach points marked in specs 07, 09, and 11 are filled here; no new call sites are invented.

`Purchase` on the Pixel side: since confirmation happens in the back-office long after the customer left, the client-side copy fires only if the customer later loads a page (their order history or the guest lookup) reporting a newly-confirmed order whose `purchaseEventId` has not yet been fired in that browser. It reuses the deterministic id, so Meta deduplicates against the CAPI copy (§6.4). If the customer never returns, the CAPI copy stands alone — which is precisely why §6.1 describes the backend copy as carrying "authoritative order data that only the server can guarantee."

### Frontend never computes a value (`frontend` §2, §8.31)

The client sends content ids and quantities; monetary values come from the backend's response or are computed server-side in the CAPI copy. No Pixel payload carries a value the browser calculated.

### Frontend build detail

This slice has **no pages and no visible UI**; its frontend is a loader, one helper, one placement table and a set of prohibitions. The bullets above stay as the summary. Everything here uses only the contract in **Backend work** (`App\Enums\MetaEvent`, `POST /api/analytics/event`).

#### Surfaces and access

| Surface | Where | Who | Failure |
| --- | --- | --- | --- |
| Pixel loader | `<x-meta-pixel>` (`resources/views/components/meta-pixel.blade.php`), included in `layouts/storefront.blade.php` only | every storefront visitor | Silent. No enabled pixel → nothing loads. A blocked script (ad-blocker, tracking prevention) → the site is unaffected. |
| Event helper | `resources/js/analytics.js` (`track`, `initPixel`), bundled by Vite | callers on storefront pages (Alpine.js components and small inline `x-init` hooks) | Never throws, never awaited, never shows UI. |
| One-shot page events | `<x-track-event name="ViewContent" :payload="...">` Blade component, which emits an `x-init` call to `track()` once on page load | server-rendered pages that need an event on load | Same. |
| Contract | `App\Enums\MetaEvent` + `CURRENCY = 'BDT'`, exported to the browser by the layout as `window.FRABRILIKE_META = @js(MetaEvent::forBrowser())` | PHP and browser | — |

No role or permission applies; there is no 403 because nothing here calls a protected route. `POST /api/analytics/event` is public, same-origin, CSRF-protected and rate-limited — a `429` or any failure is ignored.

#### Pixel loader (`<x-meta-pixel>`)

- **Config**: the enabled pixel IDs (from the Meta pixel manager / `META_PIXEL_ID`) rendered into the bootstrap snippet. No pixel → the component renders nothing, `fbq` is never defined, every later Pixel call is a no-op, and CAPI-only forwarding continues (the server records `SKIPPED` if its own config is absent). No Meta access token exists in any view, JS file or compiled asset (§6.7; acceptance 16).
- **Idempotent init**: the bootstrap runs once per full page load (Blade pages are full loads, so there is no client-side router to re-run it); `initPixel()` is still guarded by `window.fbq` so a second include cannot inject a second script. The standard stub (`fbq.queue`, `fbq.loaded`, `fbq.version`) is created before the script is appended so calls made before the script loads are queued.
- **Script**: `<script async src="https://connect.facebook.net/en_US/fbevents.js">`, the only third-party origin, matching spec 04's CSP; the inline bootstrap carries the request's CSP nonce.
- **`PageView`**: fired once per page load through `track()`, with no `content_name`. It is **never** rendered under `/admin`, because the admin layout does not include `<x-meta-pixel>` — back-office navigation must never reach Meta.
- The component adds no layout, no consent banner (Open question 4), and no `<noscript>` tracking image.

#### Event helper (`resources/js/analytics.js`)

```js
track(eventName, payload)   // eventName from window.FRABRILIKE_META.events, never 'Purchase'
```

One call produces both copies with **one** `event_id` (`crypto.randomUUID()`, the same UUID v4 strategy the server uses) (§6.4):

1. If `window.fbq` exists: `fbq('track', eventName, params, { eventID })` where `params` is built from an **allowlist** of payload keys (`content_ids`, `contents`, `content_name`, `content_category`, `search_string`, `num_items`, `content_type`, `value`, `currency`) — an unlisted key is dropped, so a caller cannot leak an extra field.
2. `fetch('/api/analytics/event', { method: 'POST', keepalive: true, headers: { 'X-CSRF-TOKEN': … } , body: { eventName, eventId, eventSourceUrl, payload: { contentIds, contents, searchString } } })`, fire-and-forget; `contentIds` capped at 50, `searchString` at 200. **The body contains no `value`**: the route rejects it with 400 and recomputes server-side (acceptance 13). `_fbp`/`_fbc` travel automatically as first-party cookies on the same origin.

Rules: both calls are wrapped in `try/catch`; the function returns `undefined` and callers never `await` it; no analytics code runs inside a click handler's critical path before the user's action has been dispatched; failures are logged at most in local development; no retry (§6.8).

Event names come **only** from `window.FRABRILIKE_META.events` (generated from `MetaEvent`). No string literal `'ViewContent'` etc. appears at a call site (acceptance 2).

#### Event placement

| Event | Where (Laravel) | When | Payload |
| --- | --- | --- | --- |
| `PageView` | `<x-meta-pixel>` in the storefront layout | once per page load | none |
| `ViewContent` | `storefront/product.blade.php` via `<x-track-event>` | once on load | product identifiers from the page's server data; `content_type: 'product'` |
| `Search` | `storefront/search.blade.php` via `<x-track-event>` | once on load with a non-empty query | `search_string` (the escaped query) |
| `AddToCart` | the add-to-cart Alpine.js handler (spec 09) | **after** `POST /api/cart/items` succeeds | the added line's id and quantity; `value` only if the cart response supplies one |
| `InitiateCheckout` | the checkout Alpine.js component (spec 11) | once per page load when step 1 shows a non-empty cart | cart line ids, `num_items`; `value` from `CheckoutPricing.totalAmount` when available |
| `AddPaymentInfo` | the checkout component | when the payment method is selected/submitted | line ids; **never** the bKash Transaction ID, screenshot, phone, or address |
| `Purchase` (Pixel copy) | `<x-meta-purchase-pixel>` on the customer order detail and guest lookup result | see below | `purchaseEventId` and the server-supplied value |

**Opportunistic Pixel `Purchase`.** `<x-meta-purchase-pixel>` is rendered on the customer order detail and the guest lookup result. When the order payload carries a non-null `purchaseEventId` that this browser has not fired yet (a fired-set in `localStorage`, read and written inside `try/catch`), it fires the Pixel `Purchase` with that exact id and the server-provided `value`/`currency`, so Meta deduplicates it against the CAPI copy (§6.4). It never posts to `/api/analytics/event` (which rejects `Purchase`).

#### Data: where values come from

Every monetary value on the Pixel side comes from a server response or server-rendered data (`CheckoutPricing.totalAmount`, the order payload's total). The browser never sums prices for analytics.

#### States

Not applicable — no UI. Failures are silent by design (§6.8).

#### Forms, responsive and accessibility

Not applicable — no forms or visible elements.

#### What the frontend must NOT do

- Put the CAPI access token, or any Meta secret, in a view, `@js()` payload, Vite env variable or compiled asset.
- Send passwords, OTPs, session tokens, bKash Transaction IDs, payment screenshots or proof, or any plain-text email/phone/name (hashing is the server's job; the browser sends none of it).
- `await` an analytics call, block navigation on it, show an error for it, or retry it.
- Fire `Purchase` from a client action, or post it to `/api/analytics/event`.
- Compute a `value` in the browser.
- Load the Pixel on any `/admin` page.

#### Conversion note

The original Next.js code computed `subtotal`/`displayTotal` from locally stored prices and passed them as the Pixel `value` for `InitiateCheckout`/`AddPaymentInfo`, sent the pathname as `content_name` on `PageView`, ran `PixelInit` under `/admin`, and logged analytics failures in production. The Laravel views and `analytics.js` must not repeat any of these. Because the API and the site now share one origin, the browser no longer needs to forward `_fbp`/`_fbc` in the request body; the server reads them from the cookies (they are excluded from `EncryptCookies` because Meta sets them).

#### Gap resolutions and frontend consequences

| Gap | Decision |
| --- | --- |
| 1 | `purchaseEventId` is returned by the customer order payloads (spec 15); `<x-meta-purchase-pixel>` fires once per id. |
| 2 | Pixel `value` for the two checkout events is `CheckoutPricing.totalAmount`, never a browser sum. |
| 3 | `AddToCart` sends `contents: [{ id, quantity }]` taken from the line just added; the server resolves the price. |
| 4 | "Newly confirmed" = `purchaseEventId !== null` and not in the fired-set. |
| 5 | Same-origin deployment: the server reads `_fbp`/`_fbc` from first-party cookies; optional `fbp`/`fbc` body fields remain accepted for robustness. |
| 6 | The CSP origins listed above are required configuration for spec 04. |

**Conflict decided.** `PageView` fires on every storefront page load, never on `/admin`; §13.16's homepage rule is satisfied because the homepage fires `PageView` and nothing else.
## Security requirements

- **CAPI access token is server-only** (§6.7) — read by one class, stored encrypted (`APP_KEY`), never in a response, never logged, never in any view, script or compiled asset.
- **All customer identifiers are hashed** before leaving the platform (§6.5) — `MetaUserData` has no plain-text field.
- **Prohibited data cannot be sent** (§6.6) — no builder reads a password, OTP, token, Transaction ID, or payment-proof field; the payload types have no slot for them.
- **Meta failures are isolated** (§6.8) — no analytics call is awaited by, or transacted with, a business operation.
- **No unsafe retry** (§6.8) — one HTTP attempt per event; the queued job has `$tries = 1`.
- **`Purchase` is server-initiated only** — the public ingestion endpoint rejects it, so a client cannot forge a purchase or fire one at submission time (§6.3).
- **Monetary values are recomputed server-side** (§8.31, §8.16) — a tampered client value cannot reach Meta or influence anything.
- **Outbound calls go through `SafeHttp`** with a host allowlist (`security` §6).
- **CSP** permits exactly the Meta script origin and no other third party (§11.5).
- **Rate limiting** on the ingestion endpoint (§11.3).
- No event payload bodies are stored, so the log cannot become a secondary PII store (`database` §4).

## Data integrity / idempotency

- **One `Purchase` per order, enforced by a unique index** (§6.3) — not by application discipline. Combined with spec 12's single reachable `CONFIRMED` write, double-counting is structurally prevented.
- **Shared `event_id` per occurrence** (§6.4) — one generator, one call site producing both channels, so Pixel and CAPI copies always deduplicate.
- **Deterministic `Purchase` id** means a delayed Pixel copy still matches its CAPI counterpart, however long afterwards it fires.
- **Post-commit emission** means an event never describes an order state that was rolled back.
- **No reversal events** (§6.3) — a cancelled order's `Purchase` stands, as the PRD explicitly accepts.
- **Values reconcile** — `meta_event_log.value_amount` records what was sent, so a mismatch against `orders.total_amount` is detectable rather than invisible.
- **Analytics never mutates business data** — no subscriber or sender writes to any table other than `meta_event_log`.

## Acceptance criteria

1. With `META_PIXEL_ID` and `META_CAPI_ACCESS_TOKEN` set, loading a product page fires a Pixel `ViewContent` and a CAPI `ViewContent` **with the same `event_id`** (verified in the network log and `meta_event_log`).
2. The same holds for `PageView`, `Search`, `AddToCart`, `InitiateCheckout`, and `AddPaymentInfo` — all seven names come from the shared constants module, with no hardcoded string at any call site.
3. Placing an order fires **no** `Purchase` on either channel (§6.3).
4. Verifying a bKash payment (`PAID_VERIFIED`) fires **no** `Purchase` (§6.3).
5. Confirming the order fires exactly one CAPI `Purchase`, with `value` equal to `orders.total_amount` and `currency: 'BDT'`.
6. Confirming a COD order fires `Purchase` on the same transition (§6.3).
7. With a coupon applied, the `Purchase` value is the **discounted** total, not the subtotal (§8.31, §6.3).
8. `MetaEventLog::where('event_name', 'Purchase')->where('order_id', $id)->count()` is 1 per enabled pixel; a forced second emission is rejected by the unique `purchase_once_key` index.
9. Cancelling or returning a confirmed order fires **no** event of any kind (§6.3).
10. With the Meta endpoint returning 500 or timing out, order confirmation still succeeds, stock still decrements, and the failure is recorded as `FAILED` (§6.8).
11. No automatic retry occurs after a failed send — exactly one outbound attempt is recorded (§6.8).
12. `POST /api/analytics/event` with `eventName: 'Purchase'` returns 400.
13. `POST /api/analytics/event` carrying a `value` field returns 400; the server computes the value from the cart (§8.31).
14. Every CAPI payload's `user_data` fields are 64-character hex hashes; no plain-text email, phone, or name appears in any outbound request (§6.5).
15. No outbound payload contains a password, OTP, token, Transaction ID, or payment-proof reference (§6.6).
16. `grep -ri "META_CAPI_ACCESS_TOKEN" resources/ public/build/` returns nothing, and no compiled asset contains a token (§6.7).
17. Unsetting `META_PIXEL_ID` leaves the storefront fully functional with no Pixel script and `SKIPPED` CAPI entries.
18. A guest order's `Purchase` carries the same hashed-identifier shape as a registered customer's, with no branch on account type (§6.5).
19. The homepage fires `PageView` only; clicking into a product fires `ViewContent` on the product page, and the homepage fires no competing content-view event (§13.16).
20. No event name outside the seven in §6.2 is ever sent — no coupon-application event exists (§8.31).
21. Every event's `currency` is `BDT` (§6.5).

## Tests required

Per the `test` skill §5 (standard coverage) — with the `Purchase` timing rule treated as high-risk, since it depends on the state machine the skill ranks first.

1. **`Purchase` timing** (§6.3) — the central rule, one test per case: not at order placement; not on payment verification; exactly once on the `CONFIRMED` transition for bKash; exactly once on `CONFIRMED` for COD.
2. **`Purchase` fires once** (§6.3) — a forced duplicate emission is blocked by the unique index; a re-confirmation attempt (rejected by spec 12 as an invalid transition) sends nothing.
3. **No reversal events** (§6.3) — cancelling or returning a confirmed order sends nothing.
4. **Shared `event_id`** (§6.4) — for each browser-initiated event, the Pixel id and the CAPI id are identical; a mismatch fails the test.
5. **Deterministic `Purchase` id** — the CAPI copy and a later Pixel copy carry the same id.
6. **Discounted value** (§6.3, §8.31) — `Purchase`, `InitiateCheckout`, and `AddPaymentInfo` values all reflect the coupon discount and equal the server-computed total.
7. **Server-side value computation** (§8.31, §8.16) — a client-submitted value is rejected, not used.
8. **`Purchase` cannot be client-initiated** (§6.3) — the ingestion endpoint rejects it.
9. **Identifier hashing** (§6.5) — email, phone, and name are hashed with Meta's normalization applied; no plain-text value appears in a captured request.
10. **Prohibited data never sent** (§6.6) — a payload-inspection test asserting the absence of password, OTP, token, Transaction ID, and proof fields; written as a key-set assertion so a future field addition fails rather than leaks.
11. **Failure isolation** (§6.8) — the `test` skill's kind of regression case: with Meta erroring or timing out, order confirmation succeeds, stock decrements, and the transaction commits. Run for both a 500 and a timeout.
12. **No unsafe retry** (§6.8) — one outbound attempt per event.
13. **Missing configuration degrades gracefully** — with no Pixel ID or token, nothing breaks and entries record `SKIPPED`.
14. **Guest parity** (§6.5) — identical payload shape for guest and registered orders.
15. **Event taxonomy is closed** (§6.2, §8.31, §13.16) — a test asserting that only the seven names can be sent, so no future feature quietly adds an eighth.
16. **Currency is always `BDT`** (§6.5).
17. **Homepage does not double-fire content views** (§13.16).

## Open questions / assumptions

1. **Graph API version.** No PRD names one, and CLAUDE.md §6 forbids guessing an external API. *Assumption:* the implementing session reads Meta's current Conversions API documentation and pins the version in `META_GRAPH_API_VERSION` so an upstream change is a configuration update rather than a code change.
2. **`fbp` / `fbc` cookie forwarding.** §6.5 lists Meta's expected fields without naming these, but Meta's own matching quality depends on them. *Assumption:* forward the `_fbp` and `_fbc` cookies from the browser to the CAPI call when present. They are Meta's own identifiers, not platform PII, so this does not conflict with §6.6.
3. **The Pixel copy of `Purchase`.** §6.3 says the transition handler triggers `Purchase` "both Pixel-side, via a value returned to the frontend or a follow-up client event, and CAPI-side, via the backend," while confirmation happens in the back-office with no customer browser present. *Assumption:* the CAPI copy is authoritative and always sent; the Pixel copy fires opportunistically when the customer next loads a page reporting the confirmed order, using the deterministic shared id. **Flagged:** for many orders the Pixel copy will simply never fire, which §6.1's rationale anticipates ("the backend copy also carries authoritative order data that only the server can guarantee").
4. **Consent / cookie banner.** No PRD mentions consent, and §11.10 warns against speculative additions. *Assumption:* no consent gate in v1; the Pixel loads when configured. **Flagged:** the platform is Bangladesh-focused, so GDPR-style consent is not automatically required, but any EU traffic would raise the question. This is a business/legal decision, not a technical one.
5. **`Search` event content.** §6.2 lists `Search`; §6.5's field list is generic. *Assumption:* send `search_string` and the resulting `content_ids` (capped), which is Meta's documented shape.
6. **Existing analytics utility.** §6.9 says to extend one "if an analytics utility/module already exists." *Assumption:* none exists before this slice, so this slice creates the single module both sides import — which is what §6.9 is protecting against having two of.
7. **Event log retention.** Not specified. *Assumption:* `meta_event_log` is retained indefinitely for `Purchase` rows (reconciliation against orders) and pruned after 90 days for the rest, since the high-volume rows have no lasting value.
