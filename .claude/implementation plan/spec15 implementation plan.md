# Spec 15 Implementation Plan — Status Sync, Track Order, Guest Lookup, Order History

## Context

Builds three separate features in Laravel on top of the state machine (spec 12) and courier layer (spec 14): courier status ingestion (webhooks + scheduled polling, both into one idempotent applier), the public Track Order page, the guest Order Number + phone lookup, and account order history. Spec: `.claude/implementation specs/15-status-sync-track-order-and-guest-lookup.md`. Reference implementation: `backend/src/services/courierSync.service.ts`, `shipmentSync.service.ts`, `controllers/courierWebhook.controller.ts`, `scripts/pollCourierStatus.ts`, `customerOrderViews.service.ts`, migration `0015`.

**Decisions carried forward:** the applier lives in spec 12's `OrderStateMachine::applyCourierStatusUpdate()`; ingestion is provider-agnostic, with the real Pathao and Steadfast adapters (spec 14) supplying parsing/verification; Track Order and guest lookup stay separate routes with separate limiters.

## Spec-vs-repo corrections

- Routes use the order number, never the internal id.
- The guest lookup is a `POST` (identifiers never in a URL).
- "Track Order" in the header, mobile menu and footer points to `/track-order` at every width.

## Backend

### Migration

`shipment_sync_events` (with `applied_dedupe_key` generated column + unique), `courier_webhook_deliveries`, shipment tracking columns (`last_synced_at`, `last_events json`, `last_estimated_delivery`, `last_delivery_area`), index on `courier_order_id`.

### Ingestion

- `POST /api/webhooks/courier/{courierCode}` (`routes/api.php`, no CSRF, `throttle:public-ceiling`): verify signature/token (`hash_equals`), record the delivery, normalize, apply; always 200 for accepted/duplicate/stale.
- `courier:poll` (scheduled every 15 minutes from cron, `withoutOverlapping()`, batch `COURIER_POLL_BATCH_SIZE`): active shipments whose courier supports tracking.

### Public pages

- `GET/POST /track-order` (`throttle:track-order`): courier-identifier lookup, `found:false` with `reason` `GENERIC`/`NOT_AVAILABLE_YET`, no order data.
- `GET/POST /orders/lookup` (`throttle:guest-order-lookup`): pair required, one generic failure, includes `purchaseEventId` and `paymentResubmissionAllowed`.
- `GET /account/orders`, `/account/orders/{orderNumber}` (`auth:customer`), scoped by the session customer id, with `statusHistory`.

## Frontend

Blade views and components as in spec 15's frontend build detail: Track Order form/result/progress trail, guest lookup form/result, account list/detail, shared status badges and items/amounts components, Track Order pre-fill through a one-time session value (never a query string).

## Tests (`tests/spec-15-tracking/`)

Webhook signature rejection; duplicate and stale updates applied once; webhook + poll same transition applied once; Track Order non-enumeration and the single honest case; guest lookup pair rule and identical failures; separate limiters; account scoping; claimed guest orders visible; no identifiers in URLs; `Cache-Control: no-store` on results.

## Order of work

Migration → applier hook → webhook route → poll command + schedule → Track Order → guest lookup → account history → views → tests.

## Verification

```bash
php artisan test --testsuite=spec15
php artisan courier:poll
php artisan schedule:list        # courier:poll every 15 minutes
```

## Open items to flag to the user

Steadfast webhook token confirmation; whether the host's cron allows the 15-minute poll (spec 23 H-1); live webhook test needs a public HTTPS URL on staging.
