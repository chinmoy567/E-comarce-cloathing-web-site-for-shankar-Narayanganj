# Spec7 Order/Payment/Shipment State Machine: Implementation Plan

> Covers PRD `07-order-state-machine.md` §5.21, built as implementation spec **12** (`.claude/implementation specs/12-order-state-machine-service.md`) on the orders schema from spec 11. The "spec7" name follows the original test-folder numbering (`tests/spec-07-order-state-machine/`).

## Context

Builds the single writer of every status column in Laravel: the three transition tables as data, `OrderStateMachine` with row locking, stock side effects, the atomic `DELIVERED`/`RETURNED` cascades, `order_status_history`, the `OrderConfirmed` event for Meta, and the direct-write guard. Reference implementation: `backend/src/services/orderStateMachine.ts`, `orderStatus.service.ts`, `paymentStatus.service.ts`, `shipmentStatus.service.ts`, `backend/migrations/0006_orders.sql`, `0015_tracking_lookup.sql`.

**Scope boundary:** the state machine itself (enums, transition validation, side effects, history, guard). Admin screens that call it are spec 13; courier ingestion is spec 15.

## 1. Database

- Value sets as `varchar(32)` + `CHECK` (no MySQL enum types), mirrored by `App\Enums\{OrderStatus,PaymentStatus,ShipmentStatus,PaymentMethod}`.
- `orders`, `shipments`, `order_status_history` come from spec 11's migration (final implemented schema, spec 23 §4).
- `shipments.status_sequence` is a **stored generated column** (`CASE shipment_status …`), replacing the PostgreSQL trigger.
- Status-write guard: `orders_status_write_guard` (and the `shipments` equivalent) `BEFORE UPDATE` trigger using `@frabrilike_transition_ctx`, created with `DB::unprepared()`. If the host refuses `CREATE TRIGGER`, the migration logs a warning and the application-level fallback applies (spec 12; spec 23 H-3).

## 2. Enums

PHP backed enums with helpers: `OrderStatus::isTerminal()`, `ShipmentStatus::ordinal()` (same values as the generated column), labels via the shared label map.

## 3. Transition tables — `app/Services/Orders/Transitions.php`

Direct transcription of §5.21.1 (bKash), §5.21.3 (COD, including `CONFIRMED → CANCELLED` and `PROCESSING → CANCELLED`), §5.21.2 (payment), §5.21.4–5.21.7 (shipment), each entry with allowed actor type, permission key, and payment-method tag. No inferred edges.

## 4. Atomic cascades (§5.21.4, §5.21.6)

1. Shipment `OUT_FOR_DELIVERY → DELIVERED` ⟹ Order `PROCESSING → DELIVERED` in the same transaction.
2. Shipment `DELIVERY_FAILED → RETURNED` ⟹ Order `PROCESSING → RETURNED` + stock restoration in the same transaction.

## 5. Service

`App\Services\Orders\OrderStateMachine::transitionOrderStatus()/transitionPaymentStatus()/transitionShipmentStatus()`:

1. `lockForUpdate()` on the order (and shipment).
2. Validate the edge for the order's payment method.
3. Authorize the actor (USER needs the permission; SYSTEM-only edges reject users).
4. Set `@frabrilike_transition_ctx = 1`, write the status, clear it in `finally`.
5. Side effects: `InventoryService::decrementStock()` on entry to `CONFIRMED` (409 `INSUFFICIENT_STOCK` on shortage), `restoreStock()` on any entry to `CANCELLED`/`RETURNED` from at/after `CONFIRMED`, courier cancellation port on cancel after shipment creation, coupon usage never restored.
6. One `order_status_history` row per applied change; audit row.
7. `OrderConfirmed::dispatch()` (`ShouldDispatchAfterCommit`) on the `CONFIRMED` write only.

`applyCourierStatusUpdate()` (used by spec 15) dedupes through `shipment_sync_events` (`applied_dedupe_key` unique) and skips stale updates by `status_sequence`.

## 6. Error handling

`InvalidTransition` (409 `INVALID_TRANSITION`), `Forbidden` (403), `Conflict` (409 `INSUFFICIENT_STOCK`, `COURIER_CANCELLATION_FAILED`), `NotFound` (404). Deadlocks (1213) retried once via `DB::transaction(…, attempts: 2)`.

## 7. System-triggered transitions (courier sync)

Webhook and `courier:poll` (spec 15) call the applier with a `SYSTEM` context. They never write a status column directly.

## 8. Tests — `tests/spec-07-order-state-machine/`

The spec 12 test list: every valid edge per method, every invalid edge rejected, payment rejection keeps `PENDING_CONFIRMATION`, independent status fields, both cascades atomic, stock decrement/restore (with concurrency), coupon not restored, history rows, authorization per edge, `Purchase` event only on `CONFIRMED` and after commit, idempotent courier sync (duplicate + stale), direct-write guard (trigger, or fallback guard + architecture test), guest/registered parity, `DELIVERED` + `PENDING_COLLECTION` allowed.

**Open question carried forward:** whether bKash `PENDING_CONFIRMATION → CONFIRMED` and COD `COD_VERIFICATION_PENDING → CONFIRMED` share one admin action — spec 13 implements them as separate actions with separate permissions (`order.confirm`, `order.cod.confirm`).

## Verification

```bash
php artisan migrate
php artisan test --testsuite=spec07
mysql> UPDATE orders SET order_status='DELIVERED' WHERE id='…';   -- staging: rejected by the trigger
```
