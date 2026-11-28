# Spec 14 — Courier Abstraction & Shipment Creation: Implementation Plan

## Context

Builds the Laravel courier layer: the data-driven `couriers` registry, the adapter contract with Pathao and Steadfast adapters, `courier_requests` audit, shipment creation with the `CREATING` lock, ambiguous-failure handling, retry/change-courier, mark-shipped, the cancellation port, and the admin shipment section and courier settings. Spec: `.claude/implementation specs/14-courier-abstraction-and-shipment-creation.md`. Reference implementation: `backend/src/services/courier/*` (registry, `PathaoAdapter`, `SteadfastAdapter`, mappings), `shipment.service.ts`, migrations `0014`, `0019`, `0026`, `0027`.

**Carried-forward facts:**

- Both adapters exist in the reference code and were verified against the live providers (Pathao production store, read-only; Steadfast keys verified). Port their behaviour exactly, including Pathao token refresh with single-flight and Steadfast's "401 = not found" quirk.
- `supports_cancel = false` for both couriers; `supports_reference_lookup = true` for Steadfast (migrations 0019, 0027).
- Duplicate-parcel guard (`UNIQUE (courier, courier_order_id)`), link-parcel, stuck-`CREATING` recovery and sync-problem flags come from migration 0026.
- Never put a real credential in `.env.example`.

## Step 0 — Pre-work

Read the current Pathao and Steadfast API documentation before porting (CLAUDE.md §6); compare with the reference adapters; record any change.

## Step 1 — Migration

`couriers` (seeded by `CourierSeeder`), `shipments` columns from 0014/0015/0026 (tracking fields, `status_sequence` generated column, `creation_outcome_unknown`, `creating_started_at`, `status_changed_at`, `sync_problem*`, composite unique), `courier_requests`, `courier_location_mappings`.

## Step 2 — Courier service layer (`app/Services/Courier/`)

`Contracts/CourierAdapter` + DTOs, `CourierRegistry` (bound by `adapter_key`), `Adapters/PathaoAdapter` (OAuth token cached in the database cache, refresh under `Cache::lock('pathao-token')`), `Adapters/SteadfastAdapter`, status normalization tables (unknown → logged and ignored), `CourierService` wrapper (SafeHttp, timeouts, `courier_requests` row with digest and duration).

## Step 3 — Shipment orchestration (`app/Services/Courier/ShipmentService.php`)

Create: lock order + shipment, guard status, set `CREATING` through the state machine, commit, call the provider outside the transaction, then write `CREATED` (or `CREATION_FAILED` with error, courier, timestamp) in a second short transaction. Ambiguous failure (timeout after send): `creation_outcome_unknown = true`; retry uses reference lookup where supported, else shows the duplicate-parcel warning. Retry, change courier, mark shipped, `cancelForOrder()` port. `shipments:recover-stuck` command for `CREATING` older than `SHIPMENT_CREATING_TIMEOUT_MINUTES`.

## Step 4 — Routes, validation, config

`routes/admin.php`: couriers list, shipment get/create/retry/change/mark-shipped, call history, courier config get/patch — permissions as in the spec. `config/services.php` → `pathao`, `steadfast` (env names kept).

## Step 5 — Frontend

`resources/views/admin/orders/partials/shipment.blade.php` + `resources/js/admin/shipment.js` (Alpine.js state machine of the section, single in-flight flag, retry dialog), `admin/settings/couriers.blade.php` (typed config fields from the adapter's `configSchema`, no credential fields).

## Step 6 — Tests (`tests/spec-14-courier/`)

Adapter contract tests with `Http::fake()` per provider (create, details, track, cancel, status mapping, unknown status), `CREATING` lock under concurrency, ambiguous failure, retry/change rules, duplicate-parcel unique, cancellation port, permission split `courier.select` vs `courier.manage`, no credential in responses or views.

## Verification

```bash
php artisan test --testsuite=spec14
php artisan shipments:recover-stuck
```

A live test consignment against a provider needs the owner's explicit approval (it creates a real parcel).

## Risks / open items

Provider API changes since the reference adapters were written; Pathao location ids (city/zone/area) mapping coverage; webhook token confirmation for Steadfast (spec 15).
