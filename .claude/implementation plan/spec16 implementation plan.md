# Spec 16 — Customer Risk Check: Implementation Plan

## Context

In the original build this plan closed gaps left by the earlier risk-check slice (see `spec9 bfraud-risk-check.md`). In the Laravel build both plans describe **one** slice: build it once, to `.claude/implementation specs/16-customer-risk-check.md`, with every decision below applied from the start. Reference implementation: `backend/src/services/fraud/*`, `controllers/admin/riskCheck.controller.ts`, migration `0016`.

## Decisions (carried forward)

1. **Routes by order number**: `GET`/`POST /admin/orders/{orderNumber}/risk-check` only (no internal-id variant).
2. **One migration, final shape**: the Laravel migration creates `customer_risk_checks` as it ended after 0016 (`risk_level` value set with CHECK, nullable `order_id` `ON DELETE SET NULL`, nullable `raw_result`/`checked_by`, `customer_id` `ON DELETE CASCADE`, `risk_score decimal(6,2)`). Imported rows already carry the mapped levels.
3. **Per-customer rate limit**: the `risk-check` limiter keys on the customer as well as the actor (spec 04).
4. **Error codes**: 422 `INVALID_PHONE_NUMBER` (or `INVALID_PHONE`) and 503 `RISK_PROVIDER_UNCONFIGURED` as `AppException` codes; 409 `ORDER_NOT_ELIGIBLE`.
5. **Provider API**: read the current BD Courier documentation first; port the reference adapter's band mapping (including `high_risk` → `HIGH`).
6. **Contract**: no `forceRefresh`, no request body, bare `RiskCheckResponse` in the `{ data }` envelope, `triggerBlockedReason`.

## Backend steps

1. Migration + `RiskLevel` enum + `CustomerRiskCheck` model.
2. `RiskCheckProvider` interface, `BdCourierProvider`, `RiskCheckResult`.
3. `CustomerRiskService` (`latestForCustomer`, `runFreshCheck` with eligibility, limiter, provider call outside the transaction, row insert, audit).
4. `Admin\RiskCheckController` + routes with `can:customer.risk.check`.

## Frontend steps

1. `admin/orders/partials/customer-risk.blade.php` + `resources/js/admin/customer-risk.js`.
2. Risk level badge component with text labels and palette colours.
3. Hidden without the permission; disabled with `triggerBlockedReason` outside CONFIRMED/PROCESSING.

## Tests (`tests/spec-16-risk-check/`)

As listed in spec 16 and the `spec9` plan; provider faked with `Http::fake()`.

## Reuse

`SafeHttp`, the limiter registry, `AuditLogger`, `Phone::normalize`, the admin order page slot from spec 13.

## Verification

```bash
php artisan test --testsuite=spec16
```

## Open items to tell the user

The provider key is configured only in `.env` on the server; a live check costs provider quota, so the first live test is run once, on a real confirmed order, with the owner's agreement.
