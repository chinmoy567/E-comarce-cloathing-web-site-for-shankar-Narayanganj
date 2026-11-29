---
name: seo
description: SEO implementation strategy for this Bangladesh e-commerce platform's Laravel Blade storefront — per-page head tags via the <x-seo> component, sitemap/robots.txt routes, canonical URLs, Open Graph, JSON-LD structured data, and SEO-friendly URLs, per .claude/project requirment documents/01-overview.md Section 1.1 and 13-homepage-cms.md Section 13.15
type: skill
version: 1.0
priority: medium
---

# SEO Skill

**For**: Bangladesh Fashion & Clothing E-Commerce Platform (Laravel Blade storefront)
**Purpose**: Make SEO implementation consistent across every storefront page instead of ad hoc per feature. This is a required part of the stack (`01-overview.md` Section 1.1 lists SEO as a first-class technology-stack item, not an afterthought) — treat gaps here with the same weight as a missing feature, not as optional polish.

This skill complements `frontend-builder` (implements pages) — read it before building or reviewing any customer-facing storefront page (product, category, homepage, search, content pages). It does not apply to the Admin/Manager back-office, which is not indexed and has no SEO requirements.

---

## 1. Head tags (Blade `<x-seo>`)

- Every storefront page (product, category, homepage, static content pages) sets its head through the one `<x-seo>` component in `layouts/storefront.blade.php`, fed by the controller (`title`, `description`, `canonical`, `image`, `type`, `robots`, `jsonLd`) — never `<title>`/`<meta>` tags written directly in a page view.
- Title and description are **dynamic per entity**: a product page's title/description reflect that product's actual name/description, not a single static site-wide string. Verify this by checking two different product pages render different metadata, not just that the mechanism exists.
- Fallback to sensible store-level defaults when entity-specific content is missing (e.g. a product with no description) — never render an empty or literally-undefined title/description.
- Homepage metadata may be overridden by an active campaign's `hero_content` per `13-homepage-cms.md` Section 13.15, falling back to store defaults otherwise — don't hardcode homepage metadata in a way that can't be overridden by CMS content.

## 2. SEO-Friendly URLs

- Product and category URLs use readable slugs derived from the name (e.g. `/product/mens-cotton-panjabi`, `/category/panjabi`, not `/product/4821` or a raw UUID). These are the same URLs the original Next.js site used, so indexed links survive the conversion.
- Slugs are stable — changing a product's display name should not silently break existing indexed URLs; if a slug must change, that's a redirect concern (see Section 5 below), not a silent 404.
- No unnecessary query-string-based pagination/filtering exposed as the canonical URL for a page that should be indexed as one entity — use path segments or ensure canonical tags point to the intended indexable version (see Section 4).

## 2.5 Website Identity

The brand name is **Frabrilike** and the canonical domain is **frabrilike.com**
(`01-overview.md` §1.0). Every title, `og:site_name`, `Organization`/`WebSite` JSON-LD
name, canonical URL, sitemap URL and `robots.txt` sitemap reference uses these.

Read them from `config/site.php` (`config('site.name')`, `config('site.url')` from `APP_URL`,
`SiteUrl::canonical()`, `page_title()`) — never hardcode the name or domain in a view, and never emit a
placeholder like "Fashion Store" or "E-commerce Platform".

## 3. Sitemap & robots.txt

- `sitemap.xml` served by a Laravel route (`SitemapController`, cached for an hour in the database cache), dynamically including all published products and categories — not a static hand-maintained list that goes stale as the catalogue changes.
- Out-of-stock, unpublished/draft, or admin-only content is **excluded** from the sitemap.
- `robots.txt` is served by a Laravel route (`RobotsController`; no static file in `public/`), allows crawling of customer-facing storefront routes and **disallows** `/admin`, `/api`, `/account`, `/cart`, `/checkout` and any internal/preview paths.
- Sitemap references the canonical domain — `https://frabrilike.com` in production — resolved from `APP_URL` through `config('site.url')`, so a staging copy (with its own `APP_URL`) canonicalizes to itself. Never hardcode a different domain than the one actually served.

## 4. Canonical URLs

- Every indexable page sets an explicit canonical URL through `<x-seo>` — required even when the URL is already "clean," since it protects against duplicate-content issues from query strings, trailing slashes, or `www`/non-`www` variants.
- A product reachable via multiple category paths (if the catalogue structure allows that) canonicalizes to one primary URL, not one canonical per category path.
- WhatsApp Click-to-Chat's product URL (`12-whatsapp-contact.md` Section 12) uses this same canonical product URL, not `window.location.href` if that would differ from canonical — keep this one source of truth.

## 5. Open Graph Metadata

- `og:title`, `og:description`, `og:image`, `og:type`, `og:url` set per page, mirroring the entity-specific metadata above (not a single site-wide OG image for every product).
- Product pages use an actual product image for `og:image` at a size that renders correctly in link previews (check the platform's minimum recommended dimensions) — not a generic logo/placeholder.
- `twitter:card` metadata set alongside Open Graph where the project's audience/channels warrant it.

## 6. JSON-LD Structured Data

- Product pages emit `Product` schema (name, image, description, price, availability, currency — BDT) via JSON-LD, matching the actual live price/stock shown on the page, not a stale cached value.
- Category/listing pages emit `BreadcrumbList` schema reflecting the real navigation path.
- Organization/website-level schema (`Organization`/`WebSite`) present at least on the homepage.
- Structured data is generated server-side (PHP arrays printed with `json_encode(..., JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG)` in a CSP-nonced `<script type="application/ld+json">`) from the same data source the visible page content uses — never a second, independently-maintained copy that can drift out of sync with what's actually displayed (a classic source of "structured data doesn't match visible content" SEO penalties).

## 7. Rendering Strategy

- Every storefront page is rendered by Blade on the server per Section 1.1, so indexable content is in the initial HTML; Alpine.js only adds interactivity on top. Never load indexable content through a client-side fetch.
- Expensive data (category tree, homepage sections) may be cached briefly in the database cache, cleared on admin edits; the page itself still renders server-side.

## 8. Performance as an SEO Input

- Homepage and product/category pages avoid render-blocking patterns that would hurt Core Web Vitals: oversized unoptimized images (use the pre-sized WebP variants with `srcset`/`sizes`, explicit `width`/`height`, `loading="lazy"` below the fold), unnecessary JavaScript on the critical path, layout shift from late-loading content (campaign banners, homepage CMS sections per `13-homepage-cms.md` Section 13.15).
- No autoplay media, no unbounded third-party script loading on storefront pages (this also matches the project's general "no decorative bloat" design principle).

---

## General rules for this project

- **Verify with real output, not just code presence** — check that two different product pages actually render different `<title>`/meta tags/JSON-LD, not just that `<x-seo>` appears in a view.
- **Sitemap and canonical URLs must stay in sync with the actual published/unpublished state of catalogue and CMS content** — a product hidden from the storefront but still in the sitemap, or vice versa, is a real bug, not a nitpick.
- **SEO metadata is backend-data-driven, never hardcoded per page** — product/category names, prices, and descriptions come from the same data source the page itself renders from, matching the project's general rule that the backend/database is the single source of truth.
- **Don't introduce a second metadata mechanism outside `<x-seo>`** (e.g. `@section('meta')` blocks written per page) — use the one component consistently across all pages.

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
