# Spec9 — Courier Fraud / Customer Risk Check

> Covers PRD `09-fraud-risk-check.md` §7, built as implementation spec **16** (`.claude/implementation specs/16-customer-risk-check.md`). The "spec9" name follows the original test-folder numbering; tests live in `tests/spec-16-risk-check/` (the folder the later implementation used).

## Context

Builds the Laravel risk check: the `customer_risk_checks` table in its final shape, `CustomerRiskService` with the BD Courier provider, the `GET`/`POST /admin/orders/{orderNumber}/risk-check` routes, the per-customer limiter, and the Customer Risk section on the admin order page. Reference implementation: `backend/src/services/fraud/*`, `controllers/admin/riskCheck.controller.ts`, migrations `0008` and `0016`.

## Scope

**In scope** — table, service, provider adapter, routes, limiter, admin section, audit, tests.

**Out of scope** — any automatic block or hold; customer-facing exposure; other providers.

## Database

One Laravel migration creates the **final** table directly (no create-then-alter history): `customer_risk_checks` with `customer_id` FK `ON DELETE CASCADE`, nullable `order_id` FK `ON DELETE SET NULL`, `phone_number varchar(20)`, `provider varchar(32)`, `risk_score decimal(6,2)`, `risk_level varchar(32)` + `CHECK IN ('LOW','MEDIUM','HIGH','UNKNOWN','CHECK_FAILED')`, counts, `raw_result json` (audit only), `checked_at datetime(6)`, nullable `checked_by`. Index `(customer_id, checked_at DESC)`.

## Backend

### Module layout

`app/Services/Fraud/CustomerRiskService.php`, `Providers/RiskCheckProvider.php` (interface), `Providers/BdCourierProvider.php`, `Providers/RiskCheckResult.php`.

### Provider API

Do not guess: read the current BD Courier API documentation first and build the adapter from it. Map the provider's bands to `LOW`/`MEDIUM`/`HIGH`/`UNKNOWN` (the implemented adapter maps `high_risk` to `HIGH`); a call failure stores `CHECK_FAILED`. Calls through `SafeHttp` with a timeout, outside any DB transaction.

### Rate limiting

`risk-check` limiter keyed **per customer** and per actor (3 per 15 minutes by default, `RL_RISK_CHECK_*`); 503 `RISK_PROVIDER_UNCONFIGURED` and 422 `INVALID_PHONE` do not spend the budget.

### Routes

`routes/admin.php`: `GET /admin/orders/{orderNumber}/risk-check` (cache only) and `POST …` (fresh check), both `can:customer.risk.check`. Resolved by order number, never by internal id.

### Behaviour

Exactly spec 16's GET/POST behaviour: eligibility only for `CONFIRMED`/`PROCESSING` (409 otherwise, nothing stored), cache by customer across orders, `raw_result` never returned, `triggerBlockedReason` when the button is disabled, audit row per check.

## Frontend

`resources/views/admin/orders/partials/customer-risk.blade.php` + Alpine.js component: loads with `GET`, "Check Customer Risk" posts with no body, shows level badge (text + colour), counts, success rate, checked-at/by, messages; hidden without the permission; wording never says "fraud".

## Security

Permission-gated server-side; key only in `.env`; no raw provider data to the browser; outbound minimality (phone only); limiter keyed per customer.

## Tests (`tests/spec-16-risk-check/`)

Caching and single provider call, status gate, per-customer limit, failure handling (timeout, no history, `CHECK_FAILED`), guest parity, permission enforcement, audit logging, `raw_result` never leaked. Provider faked with `Http::fake()`.

## Verification

```bash
php artisan test --testsuite=spec16
```

Staging browser check with the Admin account from `userid_password.md`: run a check on a CONFIRMED order, retry until rate-limited, confirm the section on a PENDING order is disabled.

## Open items to resolve during implementation

Exact provider endpoint/auth/response fields from current docs; whether the provider's score scale needs display normalization (display what it returns, invent nothing).
