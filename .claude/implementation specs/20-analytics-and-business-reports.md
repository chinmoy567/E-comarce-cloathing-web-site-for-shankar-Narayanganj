# 20 — Analytics and Business Reports (Back-office)

## Goal

After this slice the back-office reports on the business: sales and revenue trends, order and payment breakdowns, product and stock performance, customer composition including the registered-versus-guest split, courier and shipment statistics, and coupon usage against limits. Every figure is computed from the operational tables already built, respects the Analytics View permission, and is bounded and paginated so a report can never become a denial-of-service vector. This is the last slice: it reads everything the previous nineteen wrote and adds no new business behaviour.

## Requirement references

- `05-admin-operations.md` §5.9 — the complete report inventory: **Sales** (total sales, total revenue, sales trends, average order value, sales by product, sales by category); **Orders** (total, pending, confirmed, processing, delivered, cancelled, failed, returned — with `RETURNED` meaning an undelivered parcel returned to the store, **not** a post-delivery customer return, which is out of scope for v1); **Payments** (bKash orders, COD orders, pending bKash verification, verified bKash payments, rejected bKash payments, pending COD collection, collected COD payments); **Products** (best-selling, performance, stock, out-of-stock, low-stock, category performance); **Customers** (total customers including registered **and** guest references, registered vs. guest order share, new customers, returning customers, order statistics); **Courier and Shipment** (shipments by courier, shipment status statistics, delivered, failed deliveries, returned shipments, courier performance where available); **Coupons/Discounts** (total discount given, orders with vs. without a coupon, usage per coupon against its limit, most-used coupons). **Analytics must respect the permissions assigned to each role.**
- `06-rbac.md` §5.18 — `Analytics View`: Yes for Admin, **Assigned** for Manager; `Dashboard View`: Yes/Yes; `Coupon Usage View`: Yes/Yes; `Audit Log View`: Assigned for Manager.
- `05-admin-operations.md` §5.7 — customer records include registered customers and guest references, distinguished by account type; sensitive customer information only for users with the appropriate permission.
- `10-coupon-discount.md` §8.29–8.30 — the Admin coupon list and detail views this reporting builds on; §8.30 limits per-customer usage reporting to an **aggregate** without exposing customer personal details beyond what §5.7's permissions already allow — **no new customer-data exposure is introduced by the coupon feature**.
- `07-order-state-machine.md` §5.21 — the authoritative status values every count is grouped by; §5.21.11 — the three statuses are independent, so order, payment, and shipment reports are computed from their own fields.
- `05-admin-operations.md` §5.1 — stock and low-stock data; out-of-stock is derived, never stored.
- `11-security-hardening.md` §11.4 — **pagination is mandatory on every list endpoint**; **no synchronous heavy work in the request path** — report/export generation must not run synchronously in a way a burst of requests could exploit.
- `11-security-hardening.md` §11.3 — the general authenticated per-account ceiling; §11.6 — input validation.
- `08-analytics-meta.md` §6 — Meta analytics is a separate, outbound concern; this slice is internal business reporting and introduces no Meta event.
- Skills: `database` §6 (query patterns, N+1, pagination), `security` §2, `test` §5, `design` (Admin Dashboard), `backend` §2.

## Depends on

- **01** — API conventions, pagination, errors.
- **02** — `customers`, `audit_logs`.
- **03** — `auth:admin`, permission gates (`can:`).
- **04** — `auth-ceiling`.
- **05** — products, variants, stock, categories.
- **10** — `coupons`, `coupon_usages`.
- **11** — `orders`, `order_items`, `payments`.
- **12** — status history.
- **14** — `shipments`, `couriers`.

## Scope

**In scope**

- Reporting endpoints for all seven §5.9 groups.
- A shared date-range and granularity contract.
- Materialized daily rollups for the trend reports, refreshed out of band.
- The analytics frontend under the back-office.
- CSV export, generated asynchronously per §11.4.

**Out of scope / deferred**

- Any new business behaviour — this slice only reads.
- Meta Pixel/CAPI — spec **18**.
- Post-delivery customer returns — §5.9 and §5.21.7 both place them outside v1, so "Returned" means that parcel-return state only.
- Real-time dashboards or streaming — no PRD requires them, and §11.10 warns against speculative infrastructure.
- Risk-check reporting — no PRD defines any (spec 16, Open questions).

## Database changes

Migration file: `database/migrations/2026_12_01_001700_create_reporting_tables.php`

No new business tables. Reporting reads the operational tables; two additions keep §11.4's "no synchronous heavy work in the request path" satisfiable.

### `report_daily_sales` — a rollup table

| Column | Type | Null | Notes |
| --- | --- | --- | --- |
| `day` | `date` | NOT NULL | PK |
| `orders_placed` | `int` | NOT NULL | |
| `orders_confirmed` | `int` | NOT NULL | |
| `orders_delivered` | `int` | NOT NULL | |
| `orders_cancelled` | `int` | NOT NULL | |
| `orders_returned` | `int` | NOT NULL | |
| `gross_subtotal` | `decimal(14,2)` | NOT NULL | |
| `total_discount` | `decimal(14,2)` | NOT NULL | |
| `total_shipping` | `decimal(14,2)` | NOT NULL | |
| `net_revenue` | `decimal(14,2)` | NOT NULL | Sum of `total_amount` over revenue-recognized orders |
| `bkash_orders` / `cod_orders` | `int` | NOT NULL | |
| `coupon_orders` | `int` | NOT NULL | |
| `refreshed_at` | `datetime(6)` | NOT NULL | |

Refreshed by the Artisan command `reports:refresh`, run by Laravel's scheduler from the single cPanel cron entry (`hourly()` plus a nightly full-day pass, `withoutOverlapping()`), never an in-process timer (§11.4). The day boundary is the Asia/Dhaka calendar day computed from UTC timestamps (`CONVERT_TZ` is not used, because shared MySQL servers often lack the time-zone tables; the service computes the UTC start/end of each Dhaka day in PHP and queries `BETWEEN` them). Only trend and long-range reports read it; point-in-time counts (pending verification, low stock, failed shipments) query live tables, because those must be current to be operationally useful.

### Supporting indexes

- `orders (placed_at)` — range scans for every date-bounded report.
- `order_items (product_id)` and `order_items (order_id)` — best-selling and per-product aggregation.
- `shipments (courier_code, status)` — courier statistics.
- `coupon_usages (coupon_id)` — usage per coupon.
- `customers (created_at)` — new-customer counts.

## Backend work

### Shared query contract

Every report route accepts the same bounded range parameters, validated by one shared Form Request (`ReportRangeRequest`):

```text
ReportRangeRequest
  from         required|date_format:Y-m-d
  to           required|date_format:Y-m-d|after_or_equal:from   (span ≤ REPORT_MAX_RANGE_DAYS)
  granularity  nullable|in:day,week,month                        (trends only)
```

- `from` and `to` are required — no endpoint defaults to "all time," which would be an unbounded scan (§11.4).
- The range is capped at `REPORT_MAX_RANGE_DAYS` (default 366); a longer range is rejected with `400 RANGE_TOO_LARGE`.
- All list-shaped reports (sales by product, best-selling, low-stock, usage per coupon) are paginated with the spec 01 helper (§11.4).

### Revenue recognition

§5.9 asks for "total sales" and "total revenue" without defining when revenue counts. One rule, applied consistently and stated on every response so the number is never ambiguous:

> **Revenue is recognized on orders whose `order_status` is `DELIVERED`.** Orders in earlier states are reported as *pipeline* value, and `CANCELLED`/`RETURNED` orders are excluded from both.

This follows from the PRDs' own logic: a COD order's money is not collected until delivery (§3.2, §5.21.3), and an order can still be cancelled or returned from `PROCESSING` (§5.21.6, §5.21.7). Every sales response therefore carries three figures — `deliveredRevenue`, `pipelineValue`, and `cancelledValue` — rather than one number whose meaning must be guessed. See Open questions 1.

All amounts come from `orders.total_amount`, the server-computed discounted total (§8.15c), so reported revenue matches what was actually charged and what the courier was told to collect (§8.16a/b).

### Routes

All in `routes/admin.php` under `/admin/reports`, with `auth:admin` + `can:analytics.view` + `throttle:auth-ceiling`. The report pages are Blade views whose controllers call the same report services; each route below also answers JSON (for the Alpine.js range selector and the export button).

| Method | Path | §5.9 group |
| --- | --- | --- |
| `GET` | `/sales/summary` | Sales |
| `GET` | `/sales/trend` | Sales |
| `GET` | `/sales/by-product` | Sales |
| `GET` | `/sales/by-category` | Sales |
| `GET` | `/orders/summary` | Orders |
| `GET` | `/payments/summary` | Payments |
| `GET` | `/products/performance` | Products |
| `GET` | `/products/stock` | Products |
| `GET` | `/customers/summary` | Customers |
| `GET` | `/shipments/summary` | Courier and Shipment |
| `GET` | `/coupons/summary` | Coupons/Discounts |
| `POST` | `/exports` | — |
| `GET` | `/exports/{id}` | — |

`analytics.view` is `Assigned` for Manager (§5.18), so a Manager without the grant receives 403 on every one of these — §5.9's "Analytics should respect the permissions assigned to each role."

The dashboard summary from spec 13 stays gated on `dashboard.view` (Yes/Yes), because §5.18 separates the two rows: every Manager sees operational counters, but full reporting requires the assigned permission.

### Report shapes

```text
(field: type notation for the arrays the report services return to the views and JSON)
type SalesSummary = {
  range: { from: string; to: string };
  deliveredRevenue: number;        // recognized (order_status = DELIVERED)
  pipelineValue: number;           // placed, not yet delivered or cancelled
  cancelledValue: number;
  ordersDelivered: number;
  averageOrderValue: number;       // deliveredRevenue / ordersDelivered
  totalDiscountGiven: number;
  totalShipping: number;
};

type OrdersSummary = {             // §5.9 Orders — grouped by §5.21 statuses
  byStatus: Record<OrderStatus, number>;
  failedShipments: number;         // shipment_status = CREATION_FAILED or DELIVERY_FAILED
  byPaymentMethod: { BKASH: number; COD: number };
};

type PaymentsSummary = {           // §5.9 Payments — every listed line
  bkashOrders: number; codOrders: number;
  bkashPendingVerification: number;
  bkashVerified: number;
  bkashRejected: number;
  codPendingCollection: number;
  codCollected: number;
  codCollectionDiscrepancies: number;   // computed (§5.21.3)
};

type CustomersSummary = {          // §5.9 Customers
  totalCustomers: number;          // registered + guest references (§2.9.4, §5.7)
  registeredCustomers: number;
  guestReferences: number;
  newCustomersInRange: number;
  returningCustomers: number;      // ≥2 orders all-time
  ordersByRegistered: number;
  ordersByGuest: number;           // the registered vs. guest order share (§5.9)
  averageOrdersPerCustomer: number;
};

type ShipmentsSummary = {          // §5.9 Courier and Shipment
  byCourier: Array<{ courierCode: string; courierName: string; total: number;
                     delivered: number; failedDelivery: number; returned: number;
                     creationFailed: number; deliverySuccessRatePercent: number | null }>;
  byStatus: Record<ShipmentStatus, number>;
};

type CouponsSummary = {            // §5.9 Coupons/Discounts, §8.29–8.30
  totalDiscountGiven: number;
  ordersWithCoupon: number;
  ordersWithoutCoupon: number;
  topCoupons: Array<{ code: string; usageCount: number; usageLimit: number | null;
                      totalDiscount: number; distinctCustomers: number }>;
};
```

`byStatus` is keyed by the §5.21 enum values, rendered with the display labels from §3.7/§3.8 — the report never invents a status grouping the state machine does not have.

`codCollectionDiscrepancies` is computed at query time from the two status fields (§5.21.3's computed condition), never read from a stored flag.

`distinctCustomers` on a coupon is an **aggregate count only** — §8.30 permits the count of distinct customers who used a coupon but forbids exposing customer personal details beyond §5.7's existing permissions, so no customer identity appears in any coupon report.

### Products reports

`/products/performance` — units sold, revenue, and order count per product over the range, joined from `order_items`, paginated and sorted. Best-selling is this report sorted by units.

`/products/stock` — current stock per variant with a `filter` of `all | out_of_stock | low_stock`. Out-of-stock is derived from `stock_quantity = 0` and low-stock from `stock_quantity <= low_stock_threshold` (spec 05) — §5.1's rule that out-of-stock is never a stored status holds in reporting too.

### Exports (§11.4)

§11.4 forbids synchronous report generation that "a burst of requests can exhaust server resources," so CSV export is asynchronous:

1. `POST /admin/reports/exports` with a report name and range → creates a `report_exports` row (`PENDING`), dispatches `App\Jobs\GenerateReportExport` onto the database queue, returns `202` with an id.
2. The cron-driven `queue:work --stop-when-empty` run picks the job up (normally within a minute), streams the CSV in chunks (`lazyById()`, bounded by `REPORT_EXPORT_MAX_ROWS`) to the **private** disk (spec 06's storage service), and marks the row `READY` (or `FAILED` with a message). Each job is sized to finish well inside one cron cycle and PHP's time limit.
3. `GET /admin/reports/exports/{id}` returns the status and, when complete, a short-lived temporary signed download URL (`REPORT_EXPORT_URL_TTL_SEC`).

The generating query is the same one the report endpoint uses, so an export can never disagree with what the screen showed.

### Query discipline (`database` skill §6)

- Every aggregate is a single grouped SQL query — no per-row loops and no N+1 (`database` §6).
- Trend queries read `report_daily_sales`; point-in-time counts read live tables.
- Every response carries `computedAt` and, for rollup-backed figures, the rollup's `refreshed_at`, so a stale number is visibly stale rather than silently wrong.

### Error cases

| Case | Status | `code` |
| --- | --- | --- |
| Missing `from`/`to` | 400 | `VALIDATION_ERROR` |
| Range exceeds the cap | 400 | `RANGE_TOO_LARGE` |
| `from` after `to` | 400 | `VALIDATION_ERROR` |
| Missing `analytics.view` | 403 | `FORBIDDEN` |
| Export not found or not owned by the requester | 404 | `NOT_FOUND` |
| Export still running | 200 | `{ status: 'PENDING' }` |

### Contract additions (decided — resolve the frontend gaps)

```text
type ReportMeta = { computedAt: string; rollupRefreshedAt: string | null;
                    revenueRecognition: 'ORDER_STATUS_DELIVERED' };       // present on every report response

type ReportName = 'sales-summary' | 'sales-trend' | 'sales-by-product' | 'sales-by-category'
                | 'orders-summary' | 'payments-summary' | 'products-performance' | 'products-stock'
                | 'customers-summary' | 'shipments-summary' | 'coupons-summary';

type TrendPoint = { day: string /* bucket start, ISO date */;
  ordersPlaced: number; ordersConfirmed: number; ordersDelivered: number; ordersCancelled: number; ordersReturned: number;
  grossSubtotal: number; totalDiscount: number; totalShipping: number; netRevenue: number;
  bkashOrders: number; codOrders: number; couponOrders: number };           // /sales/trend → { points: TrendPoint[], meta }

type ProductSalesRow  = { productId: string; productName: string; unitsSold: number; revenue: number; orderCount: number };
type CategorySalesRow = { categoryId: string; categoryName: string; unitsSold: number; revenue: number };
type StockRow = { productId: string; productName: string; variantId: string; variantLabel: string; sku: string | null;
                  stockQuantity: number; lowStockThreshold: number | null; stockState: 'IN_STOCK' | 'LOW_STOCK' | 'OUT_OF_STOCK' };
// TopCoupon (spec above) gains couponId: string.

type CreateExportRequest = { report: ReportName; from: string; to: string };           // 202 { id, status: 'PENDING' }
type ExportStatus = { id: string; status: 'PENDING' | 'READY' | 'FAILED';
                      downloadUrl?: string; expiresAt?: string; errorMessage?: string };  // GET /exports/{id}; a fresh URL on each READY read
```

- **`GET /admin/reports/config`** (`analytics.view`) → `{ maxRangeDays: number; timezone: 'Asia/Dhaka' }`. The range cap is therefore never hard-coded in the client.
- **Time zone**: report days and `from`/`to` boundaries are **Asia/Dhaka calendar days**, stated once here and applied by every query and by `report_daily_sales.day`.
- **Sorting**: `sort` + `order=asc|desc`; allowlists — by-product and `/products/performance`: `unitsSold | revenue | orderCount` (default `unitsSold desc`); `/products/stock`: `stockQuantity | productName`; by-category: `revenue | unitsSold`. Any other key → `400 VALIDATION_ERROR`.
- Every list-shaped report includes the spec 01 `pagination` block.

## Frontend work

`/admin/reports`, visible only to holders of `analytics.view`.

- **Range selector** — presets (Today, 7 days, 30 days, This month, Custom) with the cap enforced and explained rather than silently truncating.
- **Sales** — the three headline figures (delivered revenue, pipeline, cancelled) each labelled with its meaning so no one mistakes pipeline for revenue; AOV; a trend chart; paginated sales-by-product and sales-by-category tables.
- **Orders** — counts per §5.21 status using §3.7's display labels, plus the payment-method split.
- **Payments** — every §5.9 payments line, with the COD discrepancy count linking through to spec 13's filtered order list so a number is actionable rather than merely informative.
- **Products** — best-selling table; stock table with out-of-stock and low-stock filters, each row linking to the product editor.
- **Customers** — total, registered vs. guest counts, new and returning, and the registered-vs-guest **order share** §5.9 asks for.
- **Shipments** — per-courier table with delivered, failed, returned, and success rate; status distribution.
- **Coupons** — total discount given, coupon vs. non-coupon order counts, and a most-used table showing usage against each limit (§8.29's `34 / 100` form).
- **Export** button per report, with a pending state and a download link when ready.
- Charts follow the `design` skill: the documented palette only, no gradients or decorative effects, readable at 375px, with a table equivalent beneath each chart so the data is accessible without relying on colour.
- Mobile: metric cards at 60% width scrolling horizontally, tables becoming stacked cards, 44px targets, explicit loading/empty/error states.
- Amounts formatted `৳ 1,500.00` and dates `DD MMM YYYY` via the shared helpers (`design` skill).

### Frontend build detail

The bullets above stay as the behavioural summary. This section pins the report screens, using only the endpoints and response types in **Backend work** above. The frontend displays what the backend returns: it never recomputes a figure, sums rows, or derives a total. Needs the backend does not cover are listed under **Backend gaps**.

#### Pages and access

All pages extend `layouts/admin.blade.php` and require **`analytics.view`** (`Assigned` for Manager, §5.18) through the route group's `can:` middleware.

| Route | Report group | Data (report service methods / JSON routes) |
| --- | --- | --- |
| `/admin/reports` | redirects to `/admin/reports/sales` | — |
| `/admin/reports/sales` | Sales | `/sales/summary`, `/sales/trend`, `/sales/by-product`, `/sales/by-category` |
| `/admin/reports/orders` | Orders | `/orders/summary` |
| `/admin/reports/payments` | Payments | `/payments/summary` |
| `/admin/reports/products` | Products | `/products/performance`, `/products/stock` |
| `/admin/reports/customers` | Customers | `/customers/summary` |
| `/admin/reports/shipments` | Courier and Shipment | `/shipments/summary` |
| `/admin/reports/coupons` | Coupons / Discounts | `/coupons/summary` |

(all paths are under `/admin/reports`.) A shared Blade partial `admin/reports/partials/tabs.blade.php` hosts the group tabs and the range selector. A "Reports" entry is added to the admin layout navigation inside `@can('analytics.view')`. The spec-13 dashboard at `/admin` stays gated on `dashboard.view` and is not part of this slice.

**Server 403** (a Manager without the grant, which the nav hides but a direct URL reaches): each page shows a full-page "You do not have access to reports." state; no chart, table or export control renders. A `403` on `POST /admin/reports/exports` shows the same message inline. An unauthenticated request is redirected to `/admin/login` by `auth:admin`.

#### Shared range state

`from`, `to` (and `granularity` on Sales) live in the **URL query string** (`?from=2026-09-01&to=2026-09-30&granularity=day`) so refresh, back/forward and sharing a link all restore the view; the tabs preserve them. Table page numbers use `?page=`.

#### Components

All under `resources/views/components/admin/reports/` unless stated. Pages are server-rendered from the report services; Alpine.js is used only for the range selector's Custom inputs, the export lifecycle and the Load-more/paging links.

| Component | Attributes | Reuses | Purpose |
| --- | --- | --- | --- |
| `<x-admin.reports.range-selector>` | `from`, `to`, `granularity`, `showGranularity` | `<x-form.select>`, `<x-form.input>`, `<x-admin.button>` | Preset chips (Today, 7 days, 30 days, This month, Custom) + two date inputs + an **Apply** button for Custom. |
| `<x-admin.reports.header>` | `title`, `computedAt`, `refreshedAt`, `exportKey` | export button | Title, the freshness line, the export control. |
| `<x-admin.reports.metric-card>` | `label`, `value: string`, `hint?` | — | Label 12px grey, value 18–24px bold, optional one-line meaning. |
| `<x-admin.reports.metric-row>` | `children` | — | 60%-width cards scrolling horizontally on mobile; a grid from `md`. |
| `<x-admin.reports.table>` | `columns`, `rows`, `caption`, `emptyText` | — | A real `<table>` from `md`; **stacked cards** below `md` (one card per row, label/value pairs). |
| `<x-admin.reports.pagination>` | the paginator | — | Prev/Next + "Page x of y", 48px buttons (Laravel paginator links styled with the design tokens). |
| `<x-admin.reports.trend-chart>` | `points`, `measure`, `granularity` | — | One-series line chart, hand-built SVG (see Charts). |
| `<x-admin.reports.share-bar>` | `segments: Array<{ label; count }>` | — | Proportion bar for the registered-vs-guest split. |
| `<x-admin.reports.bar-list>` | `items: Array<{ label; count }>` | — | Horizontal bars for distributions (orders by status, shipments by status). |
| `<x-admin.reports.export-button>` (Alpine.js) | `report`, `from`, `to` | `<x-admin.button>` | Async export lifecycle. |
| `<x-admin.reports.state>` | `phase`, `message`, `onRetry` | — | Loading / error / empty wrapper used by every screen. |

The shared PHP helpers supply the status labels (`status_label()`), `formatBdt()` (with an optional 2-decimal mode so report tables render `৳ 1,500.00`, design skill — one helper, not a second formatter) and the date helper. Dates render `DD MMM YYYY`.

No charting library is added (CLAUDE.md: no new technology). Charts are server-rendered inline SVG in Blade, per the `dataviz` skill's HTML/SVG method.

#### Range selector rules

- Presets compute `from`/`to` as calendar dates in the **Asia/Dhaka** zone (via `Intl.DateTimeFormat` with `timeZone`), not the viewer's zone, so "Today" means the business's day (see gap 6).
- The cap (default 366 days) is enforced and **explained**: if a Custom range exceeds it the Apply button is disabled and the text reads "Choose a range of 366 days or fewer." — never silently truncated. The constant is mirrored in `lib/admin/reports.ts` (gap 4); a backend `400 RANGE_TOO_LARGE` or `VALIDATION_ERROR` is shown with its own message as the authority.
- `from` after `to` disables Apply with "The start date must be on or before the end date."
- Changing the range aborts any in-flight requests and issues new ones; the Apply button is disabled when the pending range equals the applied one.
- `granularity` (Day/Week/Month) appears **only** on Sales (trend only, per the shared contract).

#### Per-group screens

Each screen has a `ReportHeader` (title, "Computed {computedAt}", and "Trend data refreshed {refresh time}" where the figure comes from the rollup), a short meaning line per figure, and a table equivalent under every chart.

**Sales** — `GET /sales/summary`: three headline cards, each labelled with what it means, in this order and **never combined into one "Revenue" number**: *Delivered revenue* (`deliveredRevenue` — "Recognized when an order is Delivered"), *Pipeline value* (`pipelineValue` — "Placed, not yet delivered or cancelled"), *Cancelled value* (`cancelledValue` — "Excluded from revenue"). Then cards for `ordersDelivered`, `averageOrderValue`, `totalDiscountGiven`, `totalShipping`. `GET /sales/trend` feeds `TrendChart` with a measure selector (one measure at a time) and the granularity selector. `GET /sales/by-product` and `/sales/by-category` render in paginated `ReportTable`s with the columns the backend returns (gap 1). The revenue-recognition sentence is shown on the page as static explanatory copy (gap 7).

**Orders** — `GET /orders/summary`: `byStatus` rendered as a `BarList` + table, one row per §5.21 value using `orderStatusLabel`, in the state machine's order, with zero counts shown as `0` (a real zero from the backend); `failedShipments` card ("Shipments with a failed creation or delivery"); `byPaymentMethod` as two cards (bKash, COD). Each status count links to `/admin/orders?orderStatus=<ENUM>` (spec 13's filter) so a number is actionable.

**Payments** — `GET /payments/summary`: every §5.9 line as a card or row, in this order: `bkashOrders`, `codOrders`, `bkashPendingVerification`, `bkashVerified`, `bkashRejected`, `codPendingCollection`, `codCollected`, `codCollectionDiscrepancies`. The discrepancy figure links to `/admin/orders?hasCodDiscrepancy=true` (spec 13's list filter), carries the explanation "Delivered COD orders still marked Pending Collection", and is the only figure styled as needing attention. Payment lines are never merged with order or shipment counts (§5.21.11).

**Products** — `GET /products/performance`: a paginated table (units sold, revenue, order count per product; sortable by units to give "best-selling"). `GET /products/stock` with a `filter` selector (All / Out of stock / Low stock): a paginated table of variants with current stock; the out-of-stock/low-stock distinction is the backend's filter, not computed client-side. Each row links to the product editor `/admin/catalogue/products/[id]` when a product id is supplied (gap 2).

**Customers** — `GET /customers/summary`: cards for `totalCustomers`, `registeredCustomers`, `guestReferences`, `newCustomersInRange`, `returningCustomers`, `averageOrdersPerCustomer`; and a `ShareBar` of `ordersByRegistered` vs `ordersByGuest` labelled with the two counts (the proportion is the bar's geometry, not a computed percentage shown as a figure). **Counts only — no name, phone, email or address appears anywhere in this slice.**

**Shipments** — `GET /shipments/summary`: `byCourier` table (courier name from `courierName`, `total`, `delivered`, `failedDelivery`, `returned`, `creationFailed`, `deliverySuccessRatePercent`); a `null` success rate renders "Not available", never `0%`. `byStatus` as a `BarList` + table using `shipmentStatusLabel`.

**Coupons** — `GET /coupons/summary`: cards `totalDiscountGiven`, `ordersWithCoupon`, `ordersWithoutCoupon`; a table of `topCoupons` with `code`, usage shown as **`usageCount / usageLimit`** (§8.29's `34 / 100` form; `usageLimit: null` → `34 / No limit`), `totalDiscount`, and `distinctCustomers` (an aggregate count only).

#### Charts (`dataviz` skill, constrained by the project palette)

- The project's documented palette governs (CLAUDE.md §8, `design` skill): no colour is invented, and the `dataviz` skill's default palette is **not** adopted. Series and bars use `#1F2937` (dark gray); a second series (the registered-vs-guest split) uses `#9CA3AF`. Primary red `#DC143C` is reserved for actions and is **not** a data colour; success/warning/error colours are not used for categories. Gridlines and axes use `#E5E7EB`; all text uses text tokens, never a series colour. Before implementation, run the `dataviz` skill's `validate_palette.js` on the actual pair and surface a contrast WARN as visible labels/table (it is already satisfied by the always-present table).
- **One axis, always.** A measure selector switches the single series; no dual-axis chart exists. Two measures of different scale are two charts or two selector values.
- **Legend**: none for a single-series chart (the title names it); a legend is always present for the two-segment share bar, with direct labels.
- Marks: 2px line, ≥ 8px point markers, 4px rounded bar ends on the baseline, 2px surface gap between segments, no gradient, shadow, glow or animation.
- **Hover/tap**: a tooltip per point/bar that works with touch (tap to pin) and keyboard (points are focusable); hit targets larger than the mark.
- **Accessible alternative**: every chart has `role="img"` with an `aria-label` summarising range and series, and **the table equivalent directly beneath it** (always rendered, not behind a toggle). Colour is never the only carrier of meaning.
- Readable at 375px: the chart is full width with a fixed aspect ratio; axis labels thin out (first, last, a few between) rather than overlap; values over the plot are formatted with the shared helpers (`৳ 1,500.00`, `DD MMM YYYY`).
- Render and inspect each chart at 320px and 375px before sign-off.
- Respect `prefers-reduced-motion` (there is no motion to remove).

#### Export

`<x-admin.reports.export-button>` per report group (Sales also per sub-report). Lifecycle: **Export CSV** → `POST /admin/reports/exports` with the report name and current range → `202` with an id → the button becomes "Preparing export…" (disabled, `aria-busy`) and `GET /admin/reports/exports/{id}` is polled every 3 s while the response is `{ status: 'PENDING' }`, stopping after 5 minutes with "This is taking longer than expected. Try again later." On completion it becomes a **Download CSV** link to the signed URL (`rel="noopener"`), with "This link expires shortly." If the link has expired, **Get new link** re-calls `GET /exports/:id`. `404` → "That export is no longer available." One export per report at a time (the button is disabled while one is pending); the poll is cancelled when the user leaves the page or changes the range.

#### States (every screen and widget)

| State | Behaviour |
| --- | --- |
| Loading | `ReportState` skeleton blocks at the final size (cards and table), `aria-busy` on the region. Each widget loads independently so one slow report does not blank the page. |
| Empty | "No data for this period." with the active range, plus a link to widen it; a table with no rows shows its `emptyText`; a chart with no points shows the same text instead of an empty plot. Zeros the backend returns are shown as `0`, never hidden. |
| Error | Per-widget alert with the backend message and **Retry**; `400` range errors point back at the range selector. `403` → access state above. `429` → "Too many requests. Try again in N seconds." using `retryAfter`. |
| Success | Figures with the freshness line; "Trend data refreshed {time}" makes a stale rollup visibly stale. |
| Disabled | Apply (invalid/unchanged range), export (pending), pagination at the ends. |
| Double-click | Apply and export ignore a click while a request is pending; changing params aborts prior requests so a slow earlier response can never overwrite a newer one. |

#### Responsive behaviour and accessibility

- Mobile first at 375px (checked at 320px): `MetricCardRow` cards are 60% wide and scroll horizontally with snap; tables become stacked cards; range presets are a horizontally scrolling chip row; the range inputs stack; Apply and Export are full-width 48px. At `md` cards form a grid and tables render as real tables; no page-level horizontal scroll at any width.
- Tab list is a `role="tablist"` with arrow-key navigation; the active tab is `aria-current="page"` text plus an underline, not colour alone.
- Tables carry `<caption>`, `<th scope>`, right-aligned numeric columns; stacked cards keep label/value pairs as `dl`.
- All controls ≥ 44px (48px for buttons), visible 2px focus rings, 4.5:1 text contrast, status in text.

#### Analytics

None. This is internal reporting; spec 18 introduces no event here, and the `/admin` routes must not reach Meta.

#### What the frontend must NOT do

- Compute, round, sum, average, rank or reformat-into-a-new-number any figure: no page-total of a table column, no AOV, no percentage that the backend did not supply, no "net" of pipeline and cancelled values.
- Show one "Revenue" number, or present pipeline value as revenue (§5.9, the one revenue rule).
- Call any report endpoint without `from` and `to`, default to "all time", or exceed the cap.
- Fetch every page of a list to build a client-side total; render more than one page of a paginated list.
- Show customer personal data, Transaction IDs, payment proof or risk data in any report.
- Use a dual axis, an invented colour, a rainbow scale, a 3D or animated chart, or a charting dependency.
- Hide a report from the nav as the only access control (the backend 403 is the control).
- Poll anything other than an export's status; auto-refresh reports.


#### Conversion note

The original Next.js build had no reports UI, so nothing needs reconciling. The Laravel pieces to reuse are the admin layout, the form components, the status label map, `formatBdt()`, and the paginator styling.

#### Backend gaps (all resolved — see Contract additions and Gap resolutions)

1. **Response shapes are undefined** for `/sales/trend` (points and which measures), `/sales/by-product`, `/sales/by-category`, `/products/performance`, `/products/stock` (row fields), and for `POST /exports` / `GET /exports/{id}` (request body, complete-state field names, failure state). This spec assumes the trend points mirror the `report_daily_sales` columns (`day`, `ordersPlaced`, `ordersConfirmed`, `ordersDelivered`, `ordersCancelled`, `ordersReturned`, `grossSubtotal`, `totalDiscount`, `totalShipping`, `netRevenue`, `bkashOrders`, `codOrders`, `couponOrders`), and that the selector offers `netRevenue`, `ordersPlaced`, `ordersDelivered` and `totalDiscount`. These need confirming.
2. **No product id is specified** in the product reports, so rows cannot link to the product editor; likewise no coupon id for linking `topCoupons` rows.
3. **Export report names are not enumerated** (the request takes "a report name"), and a failed export has no defined status.
4. **The range cap (`REPORT_MAX_RANGE_DAYS`) is not exposed to the client**; the frontend mirrors the default 366 and relies on the backend error if it drifts.
5. **Sort parameters** are mapped through a server allowlist but the permitted keys are not listed, so sortable column headers cannot be built beyond "units" for best-selling.
6. **Time zone of `from`/`to` day boundaries is undefined**; the frontend assumes Asia/Dhaka calendar dates.
7. **"Revenue recognition … stated on every response" has no field**, so the explanatory sentence is static frontend copy; the freshness fields' exact names (`computedAt`, the rollup's `refreshed_at`) should be confirmed in the response types.

#### Spec-vs-PRD / spec-vs-skill conflicts (decisions in Gap resolutions)

- The `design` skill's Admin Dashboard shows "Total Revenue" and "Total Orders" as single cards; §5.9 and this slice forbid a single unqualified revenue figure on the reports. The dashboard (spec 13) keeps its own definition; the reports show the three-figure form.
- The `dataviz` skill's default palette versus the project's fixed palette: the project palette wins (CLAUDE.md §8), with the validator run on the chosen pair.

#### Gap resolutions and frontend consequences

| Gap | Decision |
| --- | --- |
| 1 | All shapes defined above. The trend selector offers `netRevenue` (default), `ordersPlaced`, `ordersDelivered`, `totalDiscount`; the table under the chart lists every `TrendPoint` field for the selected range. |
| 2 | Product reports link rows to `/admin/catalogue/products/{productId}`; `topCoupons` rows link to `/admin/marketing/coupons/{couponId}`. |
| 3 | `ReportName` enumerated; `FAILED` is a defined export state (shown with `errorMessage` and a Retry). |
| 4 | `ReportRangeSelector` reads `maxRangeDays` from `/reports/config` (fetched once, cached for the session); the mirrored constant is removed. |
| 5 | Column headers sort through the allowlisted `sort`/`order` params only. |
| 6 | Presets and day boundaries use `timezone` from `/reports/config`. |
| 7 | Revenue explanation copy is keyed to `meta.revenueRecognition`; the freshness line uses `meta.computedAt` and `meta.rollupRefreshedAt`. |

**Conflicts decided.** The dashboard (spec 13) keeps its operational counters and shows no "Revenue" figure; the reports use the three-figure form. Chart colours come from the project palette only, with `validate_palette.js` run on the chosen pair at build time.

## Security requirements

- **`analytics.view` enforced server-side on every report endpoint** (§5.9, §5.18) — an `Assigned` row, so an ungranted Manager is rejected; hiding the navigation entry alone is not the control (§5.15, §5.17).
- **No customer personal data in reports** — customer figures are counts and aggregates only. §8.30 explicitly limits coupon reporting to aggregate per-customer usage "without exposing full customer personal details," and no report here returns a name, phone, email, or address. Customer records remain reachable only through spec 13's `customer.view`-gated endpoints.
- **No payment proof, Transaction IDs, or risk data** in any report — the prohibitions of §6.6, §2.9.6, and §4.16 applied consistently.
- **Mandatory pagination** on every list-shaped report (§11.4).
- **Bounded ranges** — required `from`/`to` with a maximum span, so no request can trigger an unbounded scan (§11.4).
- **Asynchronous exports** (§11.4) — no synchronous heavy generation in a request handler.
- **Export files are private** — stored on the private disk and released through a short-lived temporary signed URL scoped to the requester (spec 06).
- **Parameterized queries throughout**; no user input is concatenated into SQL, including sort keys, which are mapped through an allowlist (§11.6, `security` §6).
- **Rate limiting** under the authenticated ceiling (§11.3).
- **Reports never write** — every endpoint is read-only, so no reporting path can affect an order, a status, or a stock level.

## Data integrity / idempotency

- **One revenue rule, stated on every response.** Recognition on `DELIVERED` is applied identically everywhere, and the three figures are always reported together so a single ambiguous "revenue" number never circulates.
- **All amounts come from `orders.total_amount`** — the discounted, server-computed total (§8.15c), so reports reconcile exactly with what was charged and with what the courier collected (§8.16a/b).
- **Status counts use the §5.21 enums directly**, so a report cannot invent or merge a status; the three status kinds are counted from their own fields, never derived from one another (§5.21.11).
- **Derived values stay derived** — out-of-stock, low-stock, and the COD collection discrepancy are all computed at query time (§5.1, §5.21.3), so no report can drift from the operational truth.
- **Rollups are recomputed, not incremented** — the scheduled refresh recalculates each day's row from source, so a re-run is idempotent and a correction upstream (a late cancellation, say) is reflected on the next refresh rather than compounding.
- **Staleness is visible** — `refreshed_at` accompanies every rollup-backed figure.
- **Exports share the report queries**, so a downloaded CSV and the screen it came from cannot disagree.
- **Reads only** — nothing in this slice mutates business data, so no integrity rule from an earlier slice can be undermined here.

## Acceptance criteria

1. `GET /admin/reports/sales/summary?from=…&to=…` as Admin returns delivered revenue, pipeline value, cancelled value, orders delivered, AOV, total discount, and total shipping.
2. The same request as a Manager **without** `analytics.view` returns 403; granting it returns 200 (§5.18's `Assigned` row).
3. Omitting `from` or `to` returns 400; a range longer than the cap returns `400 RANGE_TOO_LARGE`.
4. `deliveredRevenue` equals the sum of `total_amount` over `DELIVERED` orders in the range — verified against a direct SQL query.
5. An order with a coupon contributes its **discounted** total, not its subtotal (§8.15c).
6. A cancelled order appears in `cancelledValue` and in neither of the other two figures.
7. `orders/summary` returns a count for every one of the seven §5.21 order statuses, using those exact enum keys.
8. `payments/summary` returns every line §5.9 lists, and `codCollectionDiscrepancies` matches the count of `DELIVERED` + `PENDING_COLLECTION` COD orders (§5.21.3).
9. `customers/summary` counts registered customers **and** guest references in `totalCustomers`, and reports the registered-vs-guest order share (§5.9, §5.7).
10. A guest who later claimed their account (§2.9.8) is counted once, not twice — the counts are over `customers` rows.
11. `products/stock?filter=out_of_stock` lists exactly the variants with zero stock, computed from `stock_quantity` with no stored flag (§5.1).
12. `products/stock?filter=low_stock` respects each variant's own `low_stock_threshold`.
13. `sales/by-product` is paginated, never returning more than `pageSize` rows (§11.4).
14. `shipments/summary` groups by courier from the registry, and adding a third courier makes it appear with no code change (§4.9).
15. `coupons/summary` reports usage against each coupon's limit in the §8.29 form, total discount given, and coupon vs. non-coupon order counts.
16. No coupon report exposes a customer name, phone, or email — only `distinctCustomers` as a count (§8.30).
17. No report response contains a Transaction ID, payment-proof reference, risk-check result, or customer contact detail (asserted against the serialized payloads).
18. `POST /exports` returns `202` immediately and does not block; the CSV appears via `GET /admin/reports/exports/{id}` once the queue has run, through a signed URL that expires.
19. An export file is not publicly readable, and another admin cannot fetch a colleague's export by id.
20. A trend response carries `refreshedAt` from the rollup; a point-in-time count carries `computedAt` from the live query.
21. Re-running the rollup refresh produces identical rows (idempotent recomputation).
22. Sorting a report by an unexpected field name returns 400 rather than reaching SQL (allowlisted sort keys).
23. No report endpoint performs a write — asserted by running the full report suite against a snapshot and diffing every business table.
24. At 375px, metric cards scroll horizontally, tables stack as cards, no horizontal page scroll occurs, and every chart has a readable table equivalent.

## Tests required

Per the `test` skill §5 — reporting is read-only and lower-risk than the state machine, RBAC, and coupon areas, so coverage focuses on correctness of the figures that inform business decisions and on the §11.4 abuse-resistance rules.

1. **Revenue recognition** — delivered orders count toward revenue; pending, confirmed, and processing orders count as pipeline; cancelled and returned count in neither. One test per status, since each is a distinct accounting decision.
2. **Discounted amounts** (§8.15c) — a coupon order contributes its discounted total everywhere it appears.
3. **Status counts match the enums** (§5.21) — every order status has a bucket; no status is merged or invented.
4. **Payments breakdown completeness** (§5.9) — each of the seven listed payment figures is present and correct against seeded data.
5. **COD discrepancy count is computed** (§5.21.3) — matches the live status pair and is stored nowhere.
6. **Customer composition** (§5.9, §5.7) — registered and guest references both counted; the order share splits correctly; a claimed guest is counted once.
7. **Stock reports are derived** (§5.1) — out-of-stock and low-stock computed from stock and per-variant thresholds; no stored flag consulted.
8. **Permission enforcement** (§5.18, §5.9) — `analytics.view` required on every report endpoint, tested both ungranted and granted since it is an `Assigned` row. The most important test here, because §5.9 states the requirement explicitly.
9. **No PII in reports** (§8.30, §5.7) — a key-set assertion across every report payload confirming the absence of customer names, phones, emails, addresses, Transaction IDs, payment proof, and risk data. Written as a key-set test so a future field addition fails rather than leaks.
10. **Bounded ranges** (§11.4) — missing dates and oversized ranges rejected.
11. **Pagination** (§11.4) — every list-shaped report is bounded.
12. **Sort-key allowlist** (§11.6) — an arbitrary sort field is rejected, never interpolated.
13. **Asynchronous export** (§11.4) — the request returns immediately; the file is produced out of band; the download URL is private, scoped, and expiring.
14. **Export matches the screen** — the CSV equals the report response for the same range.
15. **Rollup idempotency** — re-running the refresh yields identical rows; a late cancellation is reflected on the next refresh.
16. **Reports perform no writes** — a full-suite run leaves every business table byte-identical.
17. **Courier grouping is registry-driven** (§4.9) — a newly added courier appears with no code change.

## Open questions / assumptions

1. **Revenue recognition point.** §5.9 asks for "total sales" and "total revenue" without defining when a sale counts, while §3.2/§5.21.3 make COD money uncollected until delivery and §5.21.6/§5.21.7 allow cancellation and return from `PROCESSING`. *Assumption:* recognize revenue on `DELIVERED`, and always report delivered, pipeline, and cancelled figures side by side so no single ambiguous number circulates. **Flagged as a genuine definitional gap** — it materially changes every sales figure, and the client should confirm whether they think of revenue as recognized at confirmation or at delivery.
2. **"Failed orders."** §5.9's Orders group lists "Failed orders," but the §5.21 order-status enum has no `FAILED` value. *Assumption:* it means orders whose **shipment** failed — `CREATION_FAILED` or `DELIVERY_FAILED` — reported as `failedShipments` and labelled as such, rather than inventing an order status the state machine does not have (that enum is authoritative and §5.21.10 forbids values outside it). **Flagged.**
3. **"Courier performance information where available."** §5.9 hedges with "where available" and no PRD defines a metric. *Assumption:* delivered / failed / returned counts and a delivery success rate computed from them — all derivable from data the platform already holds, with no external provider metric invented.
4. **"Returning customers."** §5.9 lists it without a definition. *Assumption:* customers with two or more orders all-time, counted over `customers` rows so guest references with repeat orders under one phone number are included (§2.9.4's reuse rule makes this meaningful for guests too).
5. **Trend granularity and rollup refresh cadence.** Not specified. *Assumption:* day/week/month granularity, with the daily rollup refreshed hourly by Laravel's cron-driven scheduler (spec 23 H-1: on a plan limited to 15-minute cron this still holds); `refreshed_at` is always surfaced so users can see how current a figure is.
6. **Export format.** §5.9 does not mention exports at all; §11.4 only constrains how any report generation must behave. *Assumption:* CSV export is included because a reports module without one is of limited practical use, and that section's explicit mention of "report/export generation" implies exports were anticipated. It is built asynchronously precisely to satisfy that clause. **Flagged as an addition beyond the literal PRD text** — if unwanted, removing it costs nothing elsewhere.
7. **Charting library.** CLAUDE.md §2 fixes the stack but does not address libraries. *Assumption:* a lightweight charting library, or hand-rendered SVG, constrained to the documented palette with no gradients or decorative effects per the `design` skill. Each chart is paired with a table so the data is accessible and colour is never the sole carrier of meaning.
