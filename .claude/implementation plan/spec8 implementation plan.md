# Implementation Plan — Spec 08: Analytics and Meta Pixel / CAPI (Buildable Slice)

> Covers PRD `08-analytics-meta.md` §6, built as implementation spec **18** (`.claude/implementation specs/18-meta-pixel-and-conversions-api.md`). The "spec 08" name follows the original test-folder numbering (`tests/spec-08-analytics-meta/`). Gap-closing items from the later spec 18 plan are folded in.

## Context

Builds the Meta integration in Laravel: one event contract (`App\Enums\MetaEvent`), the CAPI client, identifier hashing, the public ingestion route, the `Purchase` listener + queued job, the multi-pixel manager data (`meta_pixels`, from migration 0028), and the storefront Pixel loader. Reference implementation: `shared/src/analytics/metaEvents.ts`, `backend/src/services/analytics/*`, `frontend/src/lib/analytics.ts`, `components/PixelInit.tsx`.

## What this slice builds

1. **Contract** — `App\Enums\MetaEvent` + `MetaEventContract` (currency `BDT`, payload keys, UUID v4 ids); exported to the browser as `window.FRABRILIKE_META`.
2. **Migration** — `meta_event_log` (with the `purchase_once_key` generated column + unique: Purchase once per order per pixel) and `meta_pixels` (`access_token_ciphertext` stored through Laravel's `encrypted` cast; the legacy `v1:` CHECK is dropped).
3. **Config** — `config/services.php` → `meta` (`pixel_id`, `capi_access_token`, `graph_api_version`, `test_event_code`) as fallbacks when no pixel row exists.
4. **CAPI client** — `App\Services\Meta\MetaCapiClient` through `SafeHttp` (`timeout(3)`); never throws to callers; records `SENT`/`FAILED`/`SKIPPED`.
5. **Hashing** — `App\Services\Meta\MetaUserData` (SHA-256 of normalized email, phone in international digits, names; IP/UA; `fbp`/`fbc` from first-party cookies, excluded from `EncryptCookies`).
6. **Ingestion** — `POST /api/analytics/event` (`web` group, CSRF, `throttle:public-ceiling`), Form Request rejects `Purchase` and any `value`; the server computes value from cart/catalogue prices.
7. **Purchase** — `OrderConfirmed` (after commit) → listener claims the `meta_event_log` row per enabled pixel (insert first; duplicate key = already claimed) → dispatches `App\Jobs\SendMetaEvent` with `$tries = 1` (no unsafe retry). Event id `purchase:<order_number>`; value = `orders.total_amount`; identical `contents` fields to the browser Purchase.
8. **Customer payloads** — `purchaseEventId` added to the guest lookup and customer order detail (spec 15).
9. **Frontend** — `<x-meta-pixel>` in the storefront layout only (never admin), `resources/js/analytics.js` `track()` (one id, Pixel + server copy, allowlisted params, no browser-computed value), `<x-track-event>`, `<x-meta-purchase-pixel>`.
10. **CSP** — `script-src https://connect.facebook.net`, `connect-src` and `img-src https://www.facebook.com` in `SecurityHeaders`.

## What this slice defers

Reversal/refund events (§6.3: none); consent banner (open question); `meta_event_log` retention pruning (optional `model:prune` later).

## Graph API details

Do not guess: read Meta's current Conversions API documentation at implementation time and pin `META_GRAPH_API_VERSION`; confirm whether the token is sent as `access_token` or an `Authorization` header (CLAUDE.md §6).

## Security requirements

Token server-only and encrypted at rest; never in views, `@js()`, Vite env or compiled assets; no PII in plain text; payment proof/transaction IDs never sent; outbound via `SafeHttp`; Meta failure never blocks or rolls back an order.

## Tests — `tests/spec-08-analytics-meta/`

Contract names used everywhere (no literals), hashing normalization, ingestion rejects `Purchase` and `value`, server-computed value, Purchase exactly once per pixel (unique key), only on `CONFIRMED` and after commit, `$tries = 1`, failure isolation, `purchaseEventId` present after confirmation, Pixel absent from admin pages, CSP origins present. Use `Http::fake()` and `Queue::fake()` / sync queue as needed.

## Acceptance criteria for this slice

Spec 18's acceptance list, including: one `Purchase` row per enabled pixel per order, browser and server Purchase carrying the same `event_id` and `contents`, no token in `resources/` or `public/build/`.

## Verification

```bash
php artisan test --testsuite=spec08
php artisan queue:work --stop-when-empty      # sends queued Meta events locally
```

On staging, use the Meta test event code: confirm an order, see Purchase from server and browser deduplicated under one `event_id`.
