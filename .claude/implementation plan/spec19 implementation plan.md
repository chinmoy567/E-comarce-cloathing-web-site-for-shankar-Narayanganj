# Plan — Spec 19: WhatsApp Click-to-Chat (gap-closing)

## Context

In the original build this plan closed gaps in the first WhatsApp slice (`spec12 whatsapp-contact.md`). In the Laravel build the button is built once, to `.claude/implementation specs/19-whatsapp-click-to-chat.md`, with these items included from the start. Reference implementation: `frontend/src/components/WhatsAppChatButton.tsx`, `components/product/ProductDetail.tsx`, `lib/whatsapp.ts`.

## Already proven (port the behaviour)

Fail-closed config, clause-based message building, canonical URL, stock-driven pairing, plain anchor with `target="_blank" rel="noopener noreferrer"`.

## Items to include

### A. `<x-whatsapp-chat-button>`

1. Visually hidden "(opens in a new tab)" inside the link; visible label stays "Chat on WhatsApp".
2. `min-h-[48px]`, matching Buy Now.
3. Design-token classes (`border-primary`, `text-primary`, `bg-background`), no WhatsApp green.
4. `focus-visible` 2px primary outline with 2px offset.
5. No click handler, no analytics.

### B. Product page layout

- **Breakpoint:** the design config defines `sm = 375px`, so side-by-side layout must start at `md` (768px), not `sm`; stacked full width below `md`, 8px gap.
- Wishlist and WhatsApp buttons both 48px.

### C. Out-of-scope observation

In the original build the Add to Wishlist button on the product page was not wired to spec 09. In the Laravel build it posts to `/account/wishlist` (spec 09) — check it is connected when building the product page.

## Tests (`tests/spec-19-whatsapp/`)

Rendered button markup (label, hidden text, attributes, classes), layout classes at `md`, no `x-on:click`/`@click` on the anchor.

## Verification

```bash
php artisan test --testsuite=spec19
```

Check at 375px and 768px in the browser.

## Decision for the user

None outstanding.
