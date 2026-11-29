---
name: frontend
description: Frontend implementation strategy for this Bangladesh e-commerce platform — Laravel Blade + Tailwind CSS + Alpine.js conventions (Vite built locally), the design system, backend-as-source-of-truth rules, RBAC-gated admin UI, and cross-cutting checks that must pass before any storefront or back-office page ships, per .claude/project requirment documents/ and .claude/skills/design/
type: skill
version: 1.0
priority: high
---

# Frontend Skill

**For**: Bangladesh Fashion & Clothing E-Commerce Platform
**Purpose**: A checklist of the frontend rules that recur across the spec, so `frontend-builder` and reviewers check the same list every time. This skill is the cross-cutting review layer alongside `frontend-builder.md` (which owns how-to-implement instructions) — similar to how `test` sits alongside `backend-builder`/`frontend-builder`. See also the `seo` skill for SEO-specific requirements and `.claude/skills/design/SKILL.md` for the full visual/UX system.

Read the matching numbered doc in `.claude/project requirment documents/` for the feature area before building or reviewing; this skill is the index, not a replacement for reading the actual spec section.

---

## 1. Fixed Stack (Section 1.1)

Laravel Blade templates (server-rendered), Tailwind CSS, and Alpine.js for small interactive pieces only (variant picker, cart quantity, coupon apply, address cascade, admin modals, upload preview). Vite runs **only on the developer's machine** (`npm run build`); the compiled `public/build/` is deployed and no Node runs on the server. The browser never talks to the database: pages are rendered by Laravel controllers, and the few JSON calls from Alpine.js go to same-origin Laravel routes through `resources/js/api.js` with the CSRF token.

- Views live in `resources/views/` (`layouts/`, `components/`, `storefront/`, `account/`, `admin/`, `emails/`); shared pieces are Blade components (`<x-product-card>`, `<x-seo>`, `<x-form.input>`).
- Escape everything with `{{ }}`; `{!! !!}` only for HTML sanitized on the server. Alpine.js uses `x-text`, never `x-html`, for user data.
- Every form carries `@csrf`; method spoofing (`@method('PATCH')`) for non-POST writes.
- Pass server data to Alpine.js with `@js()`; never pass secrets or internal-only fields.

## 2. The Frontend Is Never the Source of Truth

This is the single most-repeated rule across the spec — check it on every page/component:

- **Never compute prices, discounts, totals, or stock availability in the browser as the authoritative value** (Section 8.15–8.16, `10-coupon-discount.md`; Section 5.1). Views may show a preview value from the server's pricing route, but always re-render whatever the server returns at order placement — Alpine.js never recomputes and submits a final total.
- **Hiding a button with `@can`, disabling a field, or checking a role in a view is UX convenience only, never authorization** (Section 5.15/5.17). Every protected action must also handle the server's rejection (403 page or inline message) gracefully if attempted directly — don't skip building that error-handling path just because the UI already hides the option.
- **Payment, order, and shipment status are three independent values** (Section 5.21.11) — never merge them into one "status" badge or infer one from another in the UI. Render each using the exact enum values from `07-order-state-machine.md`, not illustrative narrative labels from other docs.
- **Browser-side form hints (`required`, `pattern`, Alpine.js checks) are for UX feedback only** — the Form Request is the real gate; always render `$errors` (or the JSON `details`) rather than assuming the browser already caught everything.

## 3. RBAC-Gated Admin/Manager UI (`06-rbac.md`, Section 5.18)

- Every admin action is gated by the Section 5.18 permission matrix, not just by role — a Manager without an `Assigned` permission (e.g. `coupon.create`, `courier.manage`) must not see the action (`@can`) and the route itself carries `can:<key>`.
- Remember: the frontend gate is for UX clarity only — the corresponding backend check is what actually protects the action (see Section 2 above).

## 4. Secrets & Credentials

No courier or payment credentials, database credentials, `APP_KEY`, or admin secrets in Blade output, `@js()` payloads, `VITE_*` variables, compiled assets, or browser-visible network requests (Section 4.8/5.5). Only `VITE_` variables reach the bundle, so never give a secret that prefix.

## 5. Guest & Public Flows (Section 2.9, 4.14)

Guest checkout, guest order lookup, and public Track Order are unauthenticated by design — don't gate them behind a session/login check; they're validated by submitted fields (Order Number + Phone, or courier tracking ID).

## 6. WhatsApp Click-to-Chat (`12-whatsapp-contact.md`)

Construct the `wa.me` link exactly per Section 12.5 with the one PHP helper (`WhatsAppLink::build()`) using `config('site.whatsapp_number')`, never hardcoded and never assembled in JavaScript. Respect the stock-based button pairing behavior (12.6) and explicit out-of-scope items (12.2). Product URL used should match the canonical product URL (see `seo` skill), not necessarily raw `window.location.href` if those would differ.

## 7. CMS-Driven Homepage (`13-homepage-cms.md`)

Build reusable Blade section components per Section 13.9 driven by server-supplied section/campaign data — don't hardcode homepage content the spec defines as CMS-managed. Never trust a client-side clock to decide if a campaign is live (13.7a — that's server-evaluated).

## 8. Design System (`.claude/skills/design/SKILL.md`)

- Mobile-first: design/test at 375px first, verify at 320px, enhance at 768px+.
- English-only UI chrome (buttons, labels, navigation) — no Bangla in interface text.
- No gradients, blur, drop shadows, or decorative effects — flat, not "AI slop."
- 44px minimum touch target for buttons/inputs (48px recommended); checkboxes/radios 20×20px with 28×28px tap area.
- Only the documented palette — primary red `#DC143C`, dark gray `#1F2937`, accent green `#059669`, error red `#DC2626`, text `#111827`, background `#FFFFFF`, border `#E5E7EB`. Never invent new colors.
- High-contrast text on white; no light-gray-on-white body text. No hover-only interactions on mobile. No autoplay media.

## 9. SEO (see `seo` skill for full detail)

The brand name is **Frabrilike** and the canonical domain is **frabrilike.com**
(`01-overview.md` §1.0). Page titles, the header/footer brand, `og:site_name`, canonical
URLs and JSON-LD all read from `config/site.php` (`config('site.name')`, `config('site.url')` from `APP_URL`,
`SiteUrl::canonical()`, `page_title()`) — never a hardcoded string and never a placeholder like
"Fashion Store" or "E-commerce Platform".

Every indexable storefront page sets its head through the `<x-seo>` component with entity-specific title/description/Open Graph/canonical URL/JSON-LD — SEO is a required stack item (Section 1.1), not optional polish. Every page renders its core content in the server HTML (Blade); Alpine.js only adds interactivity.

## 10. Error & Loading States

- Every page and every Alpine.js component that calls the server handles loading, error, and empty states explicitly — never assume the happy path is the only path (courier API failures, payment verification pending, out-of-stock at checkout time are all documented failure modes elsewhere in the spec, and the UI must represent them, not silently break).
- Error messages shown to the user don't leak backend internals (stack traces, raw error objects) — this mirrors the `security` skill's error-hygiene rule from the other side of the API boundary.

---

## General rules for this project

- **Write only what's needed for the requested page/component** — no speculative abstractions, no unused config, no scaffolding for pages not yet requested.
- **Follow existing project conventions once code exists** — check `resources/views/` layout, existing Blade components, `resources/js/` modules, route names and the `api.js` helper before introducing a new pattern.
- **Read the design skill before making any visual decision** — colors, spacing, breakpoints, and component specs are already decided; don't improvise them.
- **A frontend feature that trusts a client-computed price/total/permission is incomplete**, even if it "looks right" in the happy path — verify the backend actually re-validates before calling the feature done.

## Commit and push after every change (mandatory, `CLAUDE.md` §12)

This rule has no exceptions. After **every single small change** you make (one fix, one
migration, one view, one test file, one doc edit), as soon as it is verified:

1. Run the relevant tests/checks. Never commit or push broken code.
2. Check `git status` and the staged diff. Stage **only the files you changed, by explicit
   path** (never `git add -A` / `git add .`), and never stage `.env*`, keys, tokens or
   credential files.
3. Commit one small, focused change with a clear message
   (e.g. `feat(cart): ...`, `fix(checkout): ...`, `test(spec12): ...`, `docs: ...`).
4. Push to the GitHub remote (`git push`) right after the commit.
5. Never batch unrelated changes, never leave finished work uncommitted or unpushed,
   never force-push, rewrite history, or skip hooks (`--no-verify`).
6. If a commit or push fails (hook, conflict, auth), stop and fix the cause or report it.
   Do not work around it silently.

A change is not "done" until it is committed **and** pushed. Report the commit hash in
your summary.
