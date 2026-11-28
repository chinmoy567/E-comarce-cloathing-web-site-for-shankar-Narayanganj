# Spec 18 — Meta Pixel + CAPI: gap-closing plan

## Context

In the original build this plan closed gaps after the first Meta slice (`spec8 implementation plan.md`). In the Laravel build Meta is built once, to `.claude/implementation specs/18-meta-pixel-and-conversions-api.md`; the items below are part of that build. Reference implementation: `backend/src/services/analytics/{metaCapi,metaPixels.service,metaPixelTargets,metaUserData,purchaseEvent,serverValue}.ts`, `frontend/src/lib/analytics.ts`, migration `0028_meta_pixels.sql`.

**Already proven in the reference code (port, don't redesign):** the shared event contract, multi-pixel targets (every enabled pixel receives events), identical `contents` fields in browser and server Purchase, server-side value computation.

## Backend items

1. **Purchase id** is `purchase:<order_number>`.
2. **Claim first**: insert the `meta_event_log` row per pixel before sending; a duplicate key (`purchase_once_key`) means already claimed → skip.
3. **Purchase user data** from the order's contact fields only (guest parity, one path); no IP/UA after commit.
4. **`purchaseEventId`** in the guest lookup and customer order detail once the order reached `CONFIRMED`.
5. **Ingestion**: `payload.contents[{id, quantity}]` (a price/value key → 400); `fbp`/`fbc` read from first-party cookies (same origin), body fields accepted as fallback (≤256 chars).
6. **Server value** for the CAPI copy from catalogue prices of the submitted ids/quantities, currency `BDT`.
7. **Graph API**: confirm from current Meta docs whether the token goes as `access_token` or an `Authorization` header; pin the API version in config.
8. **Retention** (optional): prune non-Purchase `meta_event_log` rows older than 90 days with `model:prune` — only if the owner wants it.
9. **Queue**: `SendMetaEvent` has `$tries = 1`; queued sends run on the cron-driven worker.

## Frontend items

1. `resources/js/analytics.js`: init guard, full `fbq` stub, param allowlist, no production console logging.
2. `<x-meta-pixel>` only in the storefront layout (never `/admin`), one `PageView` per page load, no `content_name`.
3. `<x-meta-purchase-pixel>` on the account order detail and guest lookup result.
4. No browser-computed values: checkout events use `CheckoutPricing.totalAmount`; AddToCart sends ids/quantities only.
5. Search event carries capped `content_ids` of the results.
6. CSP: `script-src https://connect.facebook.net`, `connect-src` and `img-src https://www.facebook.com`.

## Tests (`tests/spec-08-analytics-meta/`)

Purchase id format, claim-first idempotency per pixel, `purchaseEventId` presence, ingestion validation, server value, `$tries = 1`, Pixel absent on admin pages, CSP header contents.

## Verification

```bash
php artisan test --testsuite=spec08
```

Staging with the Meta test event code: browser + server Purchase deduplicated under one `event_id`.

## Open points to confirm

Consent banner requirement (none in the PRDs); retention period if pruning is wanted.
