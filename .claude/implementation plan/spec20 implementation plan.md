# Spec 20 — Analytics & Business Reports: Implementation Plan

## Context

Builds the Laravel reports: the daily rollup, every §5.9 report group, bounded ranges, the async CSV export through the database queue, and the admin report pages (server-rendered tables and inline SVG charts). Spec: `.claude/implementation specs/20-analytics-and-business-reports.md`. Reference implementation: `backend/src/services/reports*.ts`, `reportRollup.service.ts`, `reportExport.service.ts`, `scripts/refreshReportRollups.ts`, `scripts/processReportExports.ts`, migration `0017`.

## Decisions carried forward

- **Date basis (one rule):** every date-bounded figure and every rollup day is bucketed by `orders.created_at` in Asia/Dhaka. MySQL stores UTC; the service computes each Dhaka day's UTC start/end in PHP (no dependency on MySQL time-zone tables).
- **Revenue rule:** `deliveredRevenue` = Σ `total_amount` where `order_status = 'DELIVERED'`; `pipelineValue` = the open statuses; cancelled value separate. One rule, stated on every report (`revenueRecognition`).
- **Range cap** from `REPORT_MAX_RANGE_DAYS` (default 366), served by `GET /admin/reports/config`.
- **Naming:** `Reports\*` (not `Analytics\*`, which is the Meta area).

## Backend

### Migration

`report_daily_sales` (`day date` PK, counters, `decimal(14,2)` sums, `refreshed_at`), `report_exports` (status/report CHECKs, `(status, created_at)` index, `storage_path` on the private disk).

### Config

`config/frabrilike.php` → `reports.max_range_days`, `reports.export_max_rows`, `reports.export_url_ttl`; limiter `RL_REPORT_EXPORT_*`.

### Code

- `App\Services\Reports\*` — one service per group (sales, orders, payments, products, customers, shipments, coupons), all reading through bounded queries; aggregate-only customer data.
- `reports:refresh` command (hourly + nightly; recomputes a day window, default last 35 days, `--from/--to`), guarded by `Cache::lock('reports-refresh')` instead of a PostgreSQL advisory lock, plus `withoutOverlapping()` in the schedule.
- Exports: `POST /admin/reports/exports` inserts `PENDING` (owner = signed-in admin) and dispatches `GenerateReportExport`; the cron-driven queue writes the CSV to the private disk in chunks and marks `READY`/`FAILED`; `GET /admin/reports/exports/{id}` returns status + temporary signed URL.
- Routes under `/admin/reports` with `can:analytics.view`.

## Frontend

Blade pages per group with shared tabs and range selector (query-string state), metric cards, tables that become stacked cards on mobile, inline SVG trend chart (no chart library), export button with polling every 3 s up to 5 minutes.

## Tests (`tests/spec-20-analytics-reports/`)

Revenue rule, Dhaka day boundaries (an order at 23:30 UTC lands on the next Dhaka day), range validation and cap, status counts match enums, permission (`analytics.view` ungranted vs granted), pagination, rollup idempotence, export lifecycle with the sync queue, signed URL expiry, no PII in customer reports.

## Build order

Migration → services (sales first) → refresh command + schedule → routes → pages → exports → tests.

## Verification

```bash
php artisan reports:refresh --from=2026-11-01 --to=2026-11-30
php artisan test --testsuite=spec20
php artisan queue:work --stop-when-empty
```

## Open items to flag to the user

Revenue recognition rule (DELIVERED) and `created_at` bucketing should be confirmed by the owner; on a 15-minute-cron plan, exports can take up to 15 minutes to appear (spec 23 H-1).
