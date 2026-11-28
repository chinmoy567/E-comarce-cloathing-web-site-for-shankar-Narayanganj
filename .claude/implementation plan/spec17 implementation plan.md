# Spec 17 — Homepage CMS & Campaigns: gap-closing plan

## Context

In the original build this plan closed contract gaps after the first CMS slice (`spec13 homepage-cms.md`). In the Laravel build the CMS is built once, to `.claude/implementation specs/17-homepage-cms-and-campaigns.md`, and every item below is part of that build rather than a later fix. Reference implementation: `backend/src/services/homepageCms/*`, `controllers/admin/{homepageSections,campaigns,homepageImages,homepagePreview}.controller.ts`.

## Phase 1 — Backend contract items (build them in from the start)

1. **Section limit**: `HomepageSectionService::create` counts sections inside the transaction; at 100 throws `Conflict` `SECTION_LIMIT_REACHED`.
2. **CMS lookups**: `GET /admin/cms/lookups/products?q&page&page_size` → `{id,name,slug,imageUrl,isActive}` and `GET /admin/cms/lookups/categories`, `can:cms.manage`, paginated, minimal projection.
3. **Attachment reads**: `GET /admin/homepage/sections/{id}/products|categories` and `GET /admin/campaigns/{id}/products|categories` return the ordered list in lookup shape.
4. **Campaign admin projection**: `displayStatus` and `sections: [{id,title}]` on list/detail.
5. **Theme/hero shapes**: `visual_theme` `{accent: PRIMARY|DARK|ACCENT, treatment: PLAIN|BORDERED}`; `hero_content` fields with length limits, URL rule, image URLs.
6. **Metadata**: `ogImageUrl` from the winning campaign's hero image (absolute `https://` or null); winner = lowest `display_order` active campaign.
7. **Error codes and caching**: `SECTION_TYPE_IMMUTABLE`, `INVALID_URL`; homepage `Cache-Control: public, max-age=60, stale-while-revalidate=300` for anonymous visitors.

## Phase 2 — Frontend (Blade + Alpine.js)

Builder rows with Publish/Disable/Enable and Delete (confirm dialog); pickers instead of UUID inputs; one reorder request with rollback on failure; section form per type; campaigns list with referencing sections; preview through the same components; one `<h1>`; `<picture>` images with `srcset`/`sizes`; `ogImageUrl` used as-is when absolute.

## Phase 3 — Tests (`tests/spec-13-homepage-cms/`)

Section limit, lookups permission (`cms.manage` only, no `product.update` needed), attachment reads ordered, campaign projection, theme/hero validation (unknown keys and raw CSS rejected), metadata winner, error codes, cache header, builder reorder rollback (feature test of the JSON route), preview not public.

## Verification

```bash
php artisan test --testsuite=spec13
```

## Open items to flag (not blocking)

Campaign tie-break rule is an assumption (lowest `display_order`); confirm with the owner when the first overlapping campaigns are planned.
