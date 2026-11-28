# 06 — File Storage (Laravel Filesystem), Product Image Upload, and the Shared Upload Pipeline

## Goal

After this slice the platform can accept, validate, store, and serve uploaded files on the Laravel filesystem of the shared host, entirely through the Laravel application. Admin/Manager users can upload, reorder, set primary, replace, and delete product and category images; the storefront and back-office render them as same-origin, pre-sized WebP images. The same upload pipeline built here is the one spec 11 uses for bKash payment screenshots and spec 17 uses for homepage/campaign imagery — with the crucial difference that product images live on the **public** disk while payment screenshots live on the **private** disk and are reachable only through an authorized, permission-checked route.

## Requirement references

- `01-overview.md` §1.1 — Laravel filesystem storage: a private disk for bKash payment screenshots and other sensitive uploads (served only through an authorized route), the public disk for product and homepage images; all access through the Laravel application.
- `05-admin-operations.md` §5.1 — "Upload and manage product images" as a catalogue capability.
- `06-rbac.md` §5.18 — `Product Image Management` (Yes / Yes) gates image operations; `CMS Management` (Yes / Assigned) gates homepage/campaign imagery (used by spec 17).
- `11-security-hardening.md` §11.4 — a larger, separately-bounded body limit only for the specific upload endpoints that need it, additionally restricted by file type and size.
- `11-security-hardening.md` §11.6 — file uploads validated by **actual content/MIME type, not just extension**, re-encoded or scanned before storage where feasible, and stored on the Laravel filesystem outside any executable path.
- `13-homepage-cms.md` §13.11 — section/campaign imagery uses the **existing** filesystem mechanism used for product images; no second storage integration; desktop and mobile images configured independently with fallback.
- `03-payment-order.md` §3.1 — the customer uploads a bKash payment screenshot; `05-admin-operations.md` §5.2–5.3 — Admin/Manager views it.
- `04-courier-shipment.md` §4.16, `02-customer.md` §2.9.6 — payment proof must never appear in public/customer-facing responses.
- `08-analytics-meta.md` §6.6 — payment screenshots must never be sent to Meta.
- `design` skill — Images section (alt text required, WebP with fallback, lazy loading, no background images, product images square 1:1); Performance (images under ~100KB, optimized).
- `seo` skill §5, §8 — `og:image` uses a real product image at a size that renders in link previews; responsive `srcset` and lazy loading below the fold.
- Spec 23 §6 (uploads) and §10 (`storage:link`, PHP-disabled public disk).

## Depends on

- **01** — Laravel app, exception taxonomy, Form Requests, config.
- **02** — `audit_logs`, `DB::transaction()`.
- **03** — `auth:admin`, permission gates.
- **04** — `UploadValidator` (content-sniffing MIME/size validator), `LimitRequestBody` for upload routes, the CSP (`img-src 'self'` already covers same-origin images), `auth-ceiling`.
- **05** — `products`, `categories`, `product_images` (table and the one-primary-per-product generated-column unique).

## Scope

**In scope**

- Two Laravel disks in `config/filesystems.php`: `public` (`storage/app/public`, served at `/storage` via `php artisan storage:link`) and `private` (`storage/app/private`, never web-served).
- A shared `App\Services\Storage\StorageService` wrapping store, delete, public-URL construction and temporary signed routes — the only class that writes uploaded files.
- `App\Services\Storage\ImagePipeline`: content validation, re-encode to WebP, strip EXIF, bound dimensions, generate responsive sizes.
- Product image routes: upload, list, reorder, set primary, update alt text, delete.
- Category image upload/clear.
- A private-file read pattern (permission-checked, short-lived temporary signed route) that spec 11 reuses verbatim for payment screenshots.
- Orphan cleanup: deleting a product or image removes the stored file in the same operation.
- Frontend: admin image manager (Blade + Alpine.js: upload, move ordering, primary selection, alt text), plus the shared `<x-product-image>` Blade component.

**Out of scope / deferred**

- The bKash screenshot **upload route and its business rules** — deferred to spec **11**, which owns payment submission. This slice provides the private disk, the validator, the pipeline, and the signed-route read pattern so spec 11 adds only the payment-specific route.
- Homepage/campaign imagery routes — deferred to spec **17**, which reuses this pipeline unchanged (§13.11).
- Storefront rendering of product galleries — deferred to spec **07**.
- Virus scanning — §11.6 says "re-encoded or scanned before storage **where feasible**"; re-encoding is implemented, scanning is not. See Open questions.
- A CDN in front of the site — §11.4 makes the CDN a deployment concern (spec 23 O-5).

## Database changes

Migration file: `database/migrations/2026_12_01_000400_create_storage_objects_table.php`

`product_images` already exists from spec 05 and gains only `storage_object_id`. One new table tracks every stored file so deletions never leak orphans and so private files carry their access classification in the database rather than only in a disk name.

### `storage_objects`

| Column | Type | Null | Default | Notes |
| --- | --- | --- | --- | --- |
| `id` | `char(36)` | NOT NULL | UUID | PK |
| `bucket` | `varchar(32)` | NOT NULL | — | The Laravel disk: `public` \| `private` (column name kept from the original schema so imported rows map 1:1) |
| `object_path` | `varchar(500)` | NOT NULL | — | Path within the disk |
| `visibility` | `varchar(16)` | NOT NULL | — | `CHECK IN ('PUBLIC','PRIVATE')` |
| `mime_type` | `varchar(100)` | NOT NULL | — | Sniffed type, not the declared one |
| `byte_size` | `int` | NOT NULL | — | Post-normalization size; `CHECK (byte_size > 0)` |
| `width` / `height` | `int` | NULL | — | For images |
| `checksum_sha256` | `char(64)` | NOT NULL | — | Of the stored bytes |
| `uploaded_by` | `char(36)` | NULL | — | FK → `users(id)`; NULL for a guest's payment screenshot |
| `owner_entity_type` | `varchar(32)` | NULL | — | `product` \| `category` \| `payment` \| `homepage_section` \| `campaign` |
| `owner_entity_id` | `char(36)` | NULL | — | |
| `created_at` | `datetime(6)` | NOT NULL | `CURRENT_TIMESTAMP(6)` | |
| `deleted_at` | `datetime(6)` | NULL | — | Set when the file is removed from the disk |

- `UNIQUE (bucket, object_path)`.
- Index on `(owner_entity_type, owner_entity_id)`.
- `product_images.storage_object_id char(36) NULL` FK → `storage_objects(id)`; `product_images.storage_path` equals `storage_objects.object_path` on the `public` disk. `product_images` remains the ordering/primary-flag source of truth; `storage_objects` is the physical-file registry.

### Disk setup

`config/filesystems.php`, created once and checked by a deploy step (`php artisan storage:link`; if the host disables `symlink()`, the `public` disk root is set to `public_html/storage` instead, spec 23 §10):

| Disk | Web-served | Max bytes | Allowed MIME |
| --- | --- | --- | --- |
| `public` | yes, at `/storage/...` | 5 MB pre-normalization | `image/jpeg`, `image/png`, `image/webp` |
| `private` | **no** | 5 MB pre-normalization | `image/jpeg`, `image/png`, `image/webp` |

Public read on `public` means an anonymous `GET /storage/products/...` works — necessary for the storefront and for `og:image` to be fetchable by crawlers (`seo` skill §5). **Write is never public**: uploads always go through a Laravel route that has passed auth, permission and validation. Nothing on the server accepts a direct file `PUT`.

`storage/app/public/.htaccess` disables script execution (`RemoveHandler .php .phtml .phar`, `php_flag engine off`, `Options -ExecCGI`), so even a file that slipped through validation could not run as PHP. Files are always written with a `.webp` (or `.jpg`) extension chosen by the server.

`private` lives under `storage/`, outside the document root. It is reachable only through the permission-checked route described below.

## Backend work

### `StorageService` (`app/Services/Storage/StorageService.php`)

The only class that writes uploaded files.

```php
public function storeImage(UploadedFile $file, string $disk /* 'public'|'private' */,
                           ?string $ownerEntityType, ?string $ownerEntityId,
                           ?string $uploadedBy): StorageObject;

public function delete(StorageObject $object): void;
public function publicUrl(StorageObject $object): string;                       // public disk only
public function temporaryUrl(StorageObject $object, int $ttlSeconds): string;   // private disk
```

`storeImage` sequence:

1. `UploadValidator::validate($file, $allowedMimeTypes, $maxBytes)` from spec 04 — `finfo` reads the real content and rejects when it disagrees with the declared type or the extension (§11.6). SVG and HTML are never allowlisted.
2. **Normalize** with `intervention/image` (GD driver): decode (an undecodable file is rejected), apply EXIF orientation, re-encode to WebP at quality 82, which drops all EXIF/metadata, and cap the longest edge at 2000px. This is §11.6's "re-encoded… before storage" and it neutralizes polyglot files, embedded scripts, and EXIF location data in one step. For public images, responsive sizes (e.g. 400, 800, 1200 px wide) are also written for `srcset`, plus a JPEG copy for `og:image` consumers that do not accept WebP (`design`: "WebP format with JPEG fallback").
3. Generate the path as `<entityType>/<entityId>/<uuid>.webp`. **The client's filename is never used** — `getClientOriginalName()` is not stored and never forms part of a path, so a crafted filename cannot traverse directories or influence the served content type.
4. `Storage::disk($disk)->put($path, $bytes)`. Public files are immutable (a replacement gets a new UUID path), so `.htaccess` on the public disk sets a one-year `Cache-Control`.
5. Insert the `storage_objects` row.

`delete` removes the file and sets `deleted_at`; if the file delete fails, the row is left intact and the error surfaces, so the registry never claims a file is gone while it is still served.

### Routes

All in `routes/admin.php`, all with `auth:admin` + `throttle:auth-ceiling`. Upload routes add `LimitRequestBody:6144`.

| Method | Path | Permission | Body limit |
| --- | --- | --- | --- |
| `POST` | `/admin/catalogue/products/{productId}/images` | `product.image.manage` | 5 MB multipart |
| `GET` | `/admin/catalogue/products/{productId}/images` | `product.update` | — |
| `PATCH` | `/admin/catalogue/products/{productId}/images/order` | `product.image.manage` | 100 KB |
| `PATCH` | `/admin/catalogue/images/{imageId}` | `product.image.manage` | 100 KB |
| `POST` | `/admin/catalogue/images/{imageId}/primary` | `product.image.manage` | 100 KB |
| `DELETE` | `/admin/catalogue/images/{imageId}` | `product.image.manage` | — |
| `POST` | `/admin/catalogue/categories/{categoryId}/image` | `category.manage` | 5 MB multipart |
| `DELETE` | `/admin/catalogue/categories/{categoryId}/image` | `category.manage` | — |

Plus the private-read pattern that spec 11 reuses:

| Method | Path | Permission | Notes |
| --- | --- | --- | --- |
| `GET` | `/admin/storage/private/{objectId}/url` | route-specific (see below) | Returns a short-lived temporary signed URL |
| `GET` | `/files/private/{objectId}` (named `files.private`, `signed` middleware) | valid signature + not expired | Streams the file with `Storage::disk('private')->response()` |

The URL-issuing route takes the required permission from the object's `owner_entity_type`: a `payment` object requires `payment.view` (§5.18 "bKash Payment View"). It refuses any object whose `visibility` is `PUBLIC` (use the public URL) and any object type it has no mapping for — an unmapped type fails closed rather than defaulting to "allowed". The issued URL is `URL::temporarySignedRoute('files.private', now()->addSeconds($ttl), ['objectId' => $id])`. The streaming route verifies the signature (Laravel `signed` middleware, keyed by `APP_KEY`), sends `Content-Type` from the stored sniffed value, `Content-Disposition: inline`, `X-Content-Type-Options: nosniff` and `Cache-Control: private, no-store`.

### Form Requests and view data

```text
UploadProductImageRequest  file: required|file|mimetypes:image/jpeg,image/png,image/webp|max:5120
                           alt_text: nullable|string|max:255
Product image view data    { id, url, srcset, altText, displayOrder, isPrimary, width, height }
ReorderImagesRequest       image_ids: required|array (full ordered list, not a delta), image_ids.*: uuid
UpdateImageRequest         alt_text: present|nullable|string|max:255
Private URL response       { "data": { "url": string, "expiresAt": ISO-8601 } }
```

### Service rules and transaction boundaries

**Upload** — the file write happens first (it cannot participate in the database transaction), then `DB::transaction()` inserts `storage_objects` and `product_images`. If the database insert fails, the already-written file is deleted in a compensating step (`try/catch` around the transaction) before the error is returned, so a failed upload leaves no orphan. The reverse order (row first, file second) is not used, because it would leave a row pointing at a nonexistent file, which is the worse failure — a broken image on the storefront rather than a few stray bytes.

**Set primary** — inside `DB::transaction()`: clear `is_primary` on the product's other images, then set it on the target. The generated-column unique from spec 05 makes a two-primary state impossible even under concurrency; the transaction makes the swap atomic so there is never a window with zero primaries.

**Reorder** — one request carrying the **full ordered list**, applied in a single transaction. This mirrors §13.12's reordering rule ("in a single request, not one request per row, to avoid an inconsistent intermediate order if the request is interrupted partway") and applies the same reasoning to image ordering.

**Delete** — inside `DB::transaction()`: delete the `product_images` row and mark the `storage_object` deleted; after commit, remove the file (and its responsive sizes). If the deleted image was primary and other images remain, the lowest `display_order` image is promoted, so a product never ends up with images but no primary.

**Product/category deletion cascade** — spec 05's delete path calls `StorageService::delete()` for every owned image before removing the parent, so deleting a product does not leak files.

### Error cases

| Case | Status | `code` |
| --- | --- | --- |
| No file in the request | 400 | `FILE_REQUIRED` |
| Content type disagrees with bytes, or type not allowlisted | 400 | `UNSUPPORTED_FILE_TYPE` |
| File exceeds the route's byte cap | 413 | `FILE_TOO_LARGE` |
| Corrupt/undecodable image | 400 | `INVALID_IMAGE` |
| Image count for a product exceeds the maximum (10) | 409 | `IMAGE_LIMIT_REACHED` |
| Reorder list does not exactly match the product's image set | 400 | `VALIDATION_ERROR` |
| Signed URL requested for a public object | 400 | `NOT_A_PRIVATE_OBJECT` |
| Signed URL requested without the object's required permission | 403 | `FORBIDDEN` |
| Invalid or expired signature on `/files/private/...` | 403 | `FORBIDDEN` |
| Disk write fails | 502 | `UPSTREAM_ERROR` (generic message; the filesystem error is logged, never returned) |

## Frontend work

- **`<x-admin.image-manager>`** in the product editor (`/admin/catalogue/products/{id}`, spec 05): a grid of image thumbnails with an upload control ("Tap to upload or take photo", 60px tall, full width — matching the `design` skill's upload-button spec from the bKash screenshot screen so both uploads look and behave the same), Move Up/Down controls (44×44px, an acceptable equivalent to drag-and-drop per §13.12's reasoning), a "Set as primary" action, and an alt-text field per image. Alt text is presented as required, with a visible hint, because the `design` skill's Images rule requires descriptive alt text. Alpine.js handles the preview and posts the multipart form with the CSRF token.
- In the browser, the file is checked for type and size **before** upload purely to give fast feedback; per the `frontend` skill §2 this is UX only and the server's rejection is still handled and displayed.
- Upload states: idle → selected (preview) → uploading (progress via `XMLHttpRequest` upload events) → success / error with the server's message. No optimistic insertion into the gallery before the server confirms.
- **`<x-product-image>`** — a Blade component rendering `<img>` with `srcset`/`sizes` set for the 2-column mobile grid, explicit `width`/`height`, `loading="lazy"` below the fold and `fetchpriority="high"` for the first gallery image (`seo` skill §8, Core Web Vitals), square 1:1 aspect for product contexts (`design`: Product card / gallery), and a neutral placeholder when a product has no image (never a broken-image icon).
- Images are same-origin (`/storage/...`), so CSP `img-src 'self'` from spec 04 already allows them.
- Uploads `POST` multipart to the Laravel route; nothing in the browser ever holds a storage credential (`frontend` skill §1).

## Security requirements

- **Uploads never bypass the application.** There is no direct-to-disk upload path; every write passes `auth:admin` (or spec 11's payment rules), `can:` and validation (§1.1, `security` skill §0).
- **Content-based validation** (§11.6): `finfo` content sniffing, not extension or declared `Content-Type`. SVG and HTML are never allowlisted, since they execute in a browsing context (`security` skill §6: "uploaded SVG/HTML can't become stored XSS").
- **Re-encoding** (§11.6) strips embedded payloads and EXIF (including GPS coordinates that would otherwise be customer PII stored alongside a product photo).
- **No execution on the public disk.** The `.htaccess` in `storage/app/public` disables PHP, and every stored name ends in a server-chosen image extension.
- **Client filenames are discarded**; paths are server-generated UUIDs, so path traversal and content-type confusion via filename are structurally impossible.
- **Separately-bounded body limits** (§11.4): the global 100 KB limit stays everywhere; only these upload routes allow ~6 MB, and PHP's `upload_max_filesize`/`post_max_size` are the outer bound.
- **Private disk for payment proof.** The `private` disk is outside the document root. Temporary signed URLs are short-lived (default 120 s, env-configurable) and issued only after a `payment.view` check. This is what makes §2.9.6's and §4.16's prohibitions ("payment proof… must never appear in the guest order-lookup or Track Order response") enforceable rather than merely conventional — a customer-facing page cannot produce a usable URL even by accident.
- **Permission enforcement** on every route per §5.18; image management is a distinct matrix row (`Product Image Management`) and is checked as such.
- **No internal leakage**: filesystem errors are logged server-side and returned to clients as a generic `UPSTREAM_ERROR` — disk paths and server directories never appear in a response.
- **File URLs are unguessable** (UUID paths), so public files are not enumerable even though read is public. Directory listing is off (`Options -Indexes`).
- **Audit**: every upload, delete, primary change, and reorder appends an `audit_logs` row with actor and entity (§5.15 rule 10).

## Data integrity / idempotency

- **No orphaned files.** A failed database write triggers a compensating file delete; a product/category delete removes its files first. The `storage_objects` registry makes an orphan detectable by query rather than invisible.
- **No dangling references.** Files are written before rows are inserted, so a `product_images` row never points at a nonexistent file.
- **Exactly one primary image** is guaranteed by spec 05's generated-column unique index, not by application discipline; the set-primary swap runs in one transaction so there is no zero-primary window, and deleting the primary promotes a successor.
- **Immutable files.** Replacing an image writes a new UUID path rather than overwriting, so a long-lived cache or an in-flight `og:image` fetch never sees a half-written file; this is also why a one-year `Cache-Control` is safe.
- **Reorder is one atomic request**, so an interrupted reorder leaves the previous order intact rather than a partial permutation (the same reasoning §13.12 applies to homepage sections).
- **Repeated uploads of identical bytes** create separate files by design (each has its own lifecycle); `checksum_sha256` is recorded for auditing and deduplication reporting, not to silently merge rows.

## Acceptance criteria

1. `php artisan storage:link` (or the documented `public_html/storage` fallback) makes `/storage/...` serve the public disk; the private disk is not reachable by any URL without a valid signature.
2. `POST /admin/catalogue/products/{id}/images` with a valid JPEG as Admin returns 201 (or redirects with success) and the image `url` loads anonymously in a browser.
3. The stored file is WebP, has no EXIF (verified with `exiftool` or equivalent), and its longest edge is ≤ 2000px, regardless of the input dimensions.
4. Uploading a file named `evil.png` whose bytes are a PHP script returns 400 `UNSUPPORTED_FILE_TYPE`, and nothing is written to the disk or to `storage_objects`.
5. Uploading an SVG returns 400 `UNSUPPORTED_FILE_TYPE`.
6. Uploading a 9 MB image returns 413 `FILE_TOO_LARGE`; a normal `POST` with a 200 KB body to a non-upload route still returns 413, proving the upload limit did not leak globally.
7. The stored file path contains no part of the uploaded filename.
8. A Manager uploading an image succeeds (`Product Image Management` is `Yes` for Manager); revoking that specific key in the test fixture and retrying returns 403, proving the route checks `product.image.manage` and not some broader permission.
9. `POST /admin/catalogue/images/{id}/primary` makes exactly one image primary; `ProductImage::where('product_id', $id)->where('is_primary', true)->count()` is 1 before and after.
10. Deleting the primary image promotes the next image; deleting the last image leaves the product with zero images and no error.
11. `PATCH .../images/order` with a list missing one of the product's images returns 400 and changes nothing.
12. `DELETE /admin/catalogue/images/{id}` removes the file — a subsequent anonymous `GET` of the old URL returns 404 — and sets `deleted_at`.
13. A file on the `private` disk is not reachable at any `/storage/...` path, and `/files/private/{id}` without a signature returns 403.
14. `GET /admin/storage/private/{objectId}/url` for a payment object as a user with `payment.view` returns a URL that works, and stops working after the TTL elapses.
15. The same request from a user without `payment.view` returns 403; from an unauthenticated caller returns 401.
16. Forcing a database failure after a successful file write leaves no file on the disk (compensating delete ran) and no row in `storage_objects`.
17. Deleting a product removes all of its image files from the disk.
18. Every upload/delete/primary/reorder produces an `audit_logs` row naming the actor.
19. A product page at 375px renders the image at 1:1 with lazy loading below the fold and no layout shift.
20. A `.php` file placed manually in `storage/app/public` is served as plain bytes (or refused), never executed.

## Tests required

Per the `test` skill §4 (input validation / upload vectors) and §5 (standard coverage for catalogue-adjacent features). Folder `tests/spec-22-storage/` (the existing storage suite folder), using `Storage::fake('public')` / `Storage::fake('private')` where the disk itself is not under test:

1. **Content-type sniffing beats the declared type and the extension** (§11.6) — a `.png`-named PHP script, a `.jpg`-named HTML file, and a real JPEG declared as `image/gif` are all rejected; a genuine JPEG/PNG/WebP is accepted. This is the named business rule: uploads are validated by actual content, not extension.
2. **SVG and HTML are never accepted** (`security` §6, stored XSS via uploaded markup).
3. **Size cap enforced per route** (§11.4) — oversize rejected; the global 100 KB limit still applies to non-upload routes.
4. **Re-encoding strips metadata** (§11.6) — an input JPEG carrying EXIF GPS produces a stored file with no EXIF.
5. **Client filename never influences the stored path** — a filename containing `../` and one containing a null byte both produce a UUID path inside the expected prefix.
6. **Payment-proof files are not publicly readable** (§2.9.6, §4.16) — no public URL exists for a private file and the unsigned streaming route fails. This is the structural guard behind "payment proof must never be exposed to customers."
7. **Signed URL requires the mapped permission** (§5.18 `payment.view`) — allowed with it, 403 without it, 401 unauthenticated; and an object type with no permission mapping fails closed.
8. **Signed URL expires** — usable before the TTL, rejected after (`$this->travel()`).
9. **Exactly one primary image** — concurrent set-primary calls leave exactly one; deleting the primary promotes a successor.
10. **Reorder is atomic and total** — a partial list is rejected; a valid list applies fully.
11. **No orphans on failure** — a simulated database failure after upload leaves no file; a simulated file-delete failure leaves the row intact rather than falsely marking it deleted.
12. **Cascade on product delete** — all owned files removed.
13. **Permission matrix rows** (§5.18) — `product.image.manage` and `category.manage` checked on their respective routes.
14. **Audit rows written** for upload, delete, primary change, reorder (§5.15 rule 10).

## Open questions / assumptions

1. **Virus/malware scanning.** §11.6 says uploads are "re-encoded or scanned before storage **where feasible**" — an either/or. *Assumption:* re-encoding through Intervention Image is implemented and satisfies the clause for image uploads, since re-encoding destroys embedded payloads far more reliably than signature scanning would for images. No AV scanner is added (shared hosting offers none to call, and it would be speculative infrastructure beyond §11.10's scope). **Flagged** if the client requires scanning for compliance reasons.
2. **`intervention/image` as a dependency.** CLAUDE.md §2 fixes the stack but does not forbid libraries. *Assumption:* Intervention Image (GD driver) is an ordinary Composer package, not a "major technology," and is required to satisfy §11.6's re-encoding clause and the `design` skill's WebP requirement. **Hosting check:** the host's GD build must include WebP support (`gd_info()['WebP Support']`); if it does not, Imagick is used instead, or JPEG output only (spec 23 H-check).
3. **Public disk served by the web server.** *Assumption:* anonymous HTTP `GET` of a public product image directly from `/storage` is required for page speed and for crawler-fetchable `og:image` (`seo` §5). All **writes** stay inside the application. If the client prefers every image to be streamed through PHP, that is a performance trade-off (it costs a PHP worker per image on a shared host), not a correctness one, and only `publicUrl()` changes.
4. **Image count and size limits.** No PRD gives a maximum image count per product or a maximum upload size; §11.4 only says the limit must be "separately bounded." *Assumption:* 10 images per product and a 5 MB pre-normalization cap, both env-configurable. The `design` skill's "< 100KB each" target refers to the **delivered** image, which WebP re-encoding plus the responsive sizes achieve from a larger source.
5. **Signed URL TTL.** Not specified. *Assumption:* 120 seconds, env-configurable (`PAYMENT_PROOF_URL_TTL_SEC`) — long enough to render an admin screenshot view, short enough that a leaked URL is near-useless.
6. **Alt text.** The `design` skill requires descriptive alt text on all images, but no PRD makes it mandatory at upload. *Assumption:* the field is required in the admin UI and nullable in the schema, so pre-existing rows are not invalidated; an empty alt is rendered as `alt=""` (decorative) rather than as the filename.
7. **Request-time re-encoding on a shared CPU** (spec 23 H-4). Re-encoding a 5 MB image plus responsive sizes runs inside the upload request. If this approaches `max_execution_time` on the host, the responsive sizes move to a queued job while the main WebP is still produced in the request.
