# Spec 21 — Shipping Fee Computation: Implementation Plan

## Context

Builds the one authority for `shipping_amount` in Laravel: the zone/rate tables, `ShippingCalculator::computeShipping()`, the shared `CheckoutPricing::priceCheckout()`, the advisory quote route, the zones admin, and the checkout shipping line. Built **before spec 11**, which calls it. Spec: `.claude/implementation specs/21-shipping-fee-computation.md`. Reference implementation: `backend/src/services/shipping/*`, `checkoutPricing.ts`, migration `0018_shipping.sql`.

## Decisions carried forward

1. **One pricing function**: `priceCheckout()` runs cart pricing (spec 09) → coupon (spec 10) → shipping, and both `POST /api/checkout/validate` and `createOrder()` call it.
2. **Routes**: `POST /api/checkout/validate` returns `CheckoutPricing`; `GET /api/shipping/quote` is advisory and coupon-unaware; `GET /api/checkout/config` returns payment methods and the merchant bKash number only.
3. **Total composition CHECK**: `orders_total_composition_check` is added after the import verifies every row passes it (spec 23 §4.3); otherwise it stays app-enforced.
4. **Metropolitan rule**: `area_unit_type = 'THANA'` means metropolitan; the browser never sends a boolean.
5. **Seed rates** (configuration, not code): Inside Dhaka 60, Dhaka Suburbs 100, Outside Dhaka 120 (default zone); the owner can change them in the admin.

## Backend

**Migration** `2026_12_01_000850_create_shipping_tables.php`: `shipping_zones` (`default_flag` generated column + unique), `shipping_zone_districts` (`district_key` generated column + unique with `metro_only`), `shipping_rates` (strategy CHECKs, supersede-only), `shipping_unmatched_districts`, `orders.shipping_zone_code`. `ShippingZoneSeeder` seeds the three zones and rates idempotently.

**New files:** `app/Services/Shipping/ShippingCalculator.php`, `ShippingAdminService.php`, `app/Services/Checkout/CheckoutPricing.php`, Form Requests for zones/rates/validate, `Api\ShippingQuoteController`, `Api\CheckoutValidateController`, `Admin\ShippingController`.

**Modify:** spec 11's `OrderCreationService` calls `priceCheckout()` after the coupon is final; unmatched districts are upserted (`occurrences + 1`) when an address falls to the default zone.

## Frontend

Cart shows "Calculated at checkout"; checkout shows Subtotal / Discount / Shipping / Total from `CheckoutPricing` only, refreshed (debounced, abortable) on district, area type or coupon change; `<x-checkout.shipping-line>` and `<x-checkout.free-shipping-hint>`; admin `/admin/settings/shipping` with zone cards, zone form, rate form, confirmation dialog, unmatched districts panel; no delete controls.

## Tests (`tests/spec-21-shipping/`)

Zone resolution order (metro district, district, default), exactly one default zone (DB), case/whitespace-insensitive district unique, FLAT/FREE/FREE_OVER_THRESHOLD, shipping added after discount, preview equals placed order, rate supersede not mutate, unmatched-district counter, client-supplied shipping/total rejected, `system.configure` required.

## Build order

Migration + seeder → calculator → priceCheckout → validate/quote routes → admin routes → checkout/cart views → admin views → tests → spec 11 integration.

## Verification

```bash
php artisan migrate && php artisan db:seed --class=ShippingZoneSeeder
php artisan test --testsuite=spec21
```

## Open items for the client (not blocking)

Actual rates and free-shipping thresholds; which districts count as Dhaka Suburbs beyond Gazipur and Narayanganj.
