# Spec 12 — WhatsApp Product Contact (Click-to-Chat) — Implementation Plan

> Covers PRD `12-whatsapp-contact.md`, built as implementation spec **19** (`.claude/implementation specs/19-whatsapp-click-to-chat.md`). The "spec 12" name follows the PRD number.

## Context

One config value, one PHP helper and one Blade component — no route, table, package or SDK. The product detail page (spec 07) renders the button next to Buy Now (in stock) or Add to Wishlist (out of stock). Reference implementation: `frontend/src/lib/whatsapp.ts`, `components/WhatsAppChatButton.tsx`, `components/product/ProductDetail.tsx`.

**Scope note (carried forward):** the button lives on the customer-facing product detail page only — no floating site-wide widget.

## 1. Config: WhatsApp number (fail-closed, single source of truth)

`WHATSAPP_NUMBER` in `.env` → `config/site.php` `whatsapp_number`. `App\Support\WhatsAppLink::number()` validates once per request (`/^[1-9]\d{7,15}$/`, international digits, no `+`); unset or malformed → `null` → no button; a local-only log warning flags a malformed value.

## 2. Link builder: `WhatsAppLink::build()`

Builds `Hello, I am interested in {name}. [Product ID: {sku}.] [{size}, {colour}.] Is this product available? {canonical URL}` from complete clauses (no empty placeholders), `rawurlencode()` on the whole message, canonical URL from `SiteUrl::canonical()` (never the current request URL with tracking params).

## 3. Component: `<x-whatsapp-chat-button>`

Plain `<a target="_blank" rel="noopener noreferrer">`, label exactly "Chat on WhatsApp" plus visually hidden "(opens in a new tab)", 48px min height, design tokens (no WhatsApp green), visible focus outline, no click handler and no analytics. Renders nothing when the href is null.

## 4. Integration contract (product page)

The product controller passes a default href plus a `variantId → href` map built with the helper; the Alpine.js variant selector picks the matching href. Layout: stacked full width below `md`, side by side from `md`, 8px gap.

## 5. Tests (`tests/spec-19-whatsapp/`)

Fail-closed config (unset, empty, malformed), message assembly with and without SKU/size/colour, no "undefined"/empty clause, encoding round-trip (spaces, `&`, `#`, `?`, quotes, Bangla), canonical URL used, `<a>` attributes, stock-driven pairing on the rendered product page, no analytics hook on the button.

## Files touched

`config/site.php`, `app/Support/WhatsAppLink.php`, `resources/views/components/whatsapp-chat-button.blade.php`, the product controller and `storefront/product.blade.php`.

## Explicitly not done

WhatsApp Business/Cloud API, templates, webhooks, chat widget, any new route or package, customer data in the message.

## Verification

```bash
php artisan test --testsuite=spec19
```

With `WHATSAPP_NUMBER=8801XXXXXXXXX` on staging, open an in-stock and an out-of-stock product on a phone and on desktop; the link opens WhatsApp with the pre-filled message.
