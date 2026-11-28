# 02 - System Architecture

Source: `.claude/CLAUDE.md` section 3, `.claude/implementation specs/23-laravel-mysql-conversion.md` §1–§3.
The Laravel application is the business-logic authority. The browser is never trusted for prices, stock, auth or order state.
Everything below runs on **one shared cPanel host** (PHP 8.3 + MySQL + cron; no Node, Redis or long-running process at runtime).

## 1. High-level components

```mermaid
flowchart TB
    subgraph Client["Browser"]
        SF["Storefront<br/>customer and guest"]
        AD["Admin / Manager back-office"]
        PIXEL["Meta Pixel (browser)"]
        ALP["Alpine.js<br/>small interactive pieces"]
    end

    subgraph HOST["Shared cPanel host"]
        subgraph APP["Laravel 12 / PHP 8.3"]
            MW["Middleware<br/>request id, security headers, CSRF,<br/>rate limit, auth guards, can: permission"]
            RT["Routes<br/>web.php (pages), admin.php, api.php (JSON, webhooks)"]
            CT["Controllers"]
            FR["Form Requests<br/>validation, unknown fields rejected"]
            SV["Services - business rules<br/>checkout, OrderStateMachine, shipment,<br/>coupon, shipping, inventory, reports"]
            EL["Eloquent models<br/>bound queries"]
            BL["Blade views + components<br/>SEO: x-seo, sitemap, robots, JSON-LD"]
            AX["External service classes<br/>courier, fraud, Meta CAPI, mail"]
            Q["Database queue jobs<br/>SendMetaEvent, GenerateReportExport"]
            CMD["Artisan commands<br/>courier:poll, reports:refresh,<br/>shipments:recover-stuck, db:backup"]
        end
        CRON["cron every minute<br/>php artisan schedule:run"]
        DB[("MySQL 8<br/>InnoDB, utf8mb4")]
        FS[("Laravel filesystem<br/>public: product + CMS images<br/>private: payment proofs, exports, backups")]
    end

    subgraph EXT["External services"]
        PATHAO["Pathao"]
        STEAD["Steadfast"]
        BDC["BD Courier<br/>fraud / risk API"]
        META["Meta Conversions API"]
        SMTP["SMTP mail"]
        WA["WhatsApp click-to-chat<br/>wa.me link"]
    end

    SF -->|HTTPS pages, forms| MW
    AD -->|HTTPS pages, forms| MW
    ALP -->|same-origin JSON + CSRF| MW
    PIXEL -.->|browser events| META
    MW --> RT --> CT --> FR --> SV --> EL --> DB
    CT --> BL
    SV --> FS
    SV --> AX
    SV --> Q
    AX --> PATHAO
    AX --> STEAD
    AX --> BDC
    AX --> META
    AX --> SMTP
    PATHAO -.->|webhook| RT
    STEAD -.->|webhook| RT
    CRON --> CMD --> SV
    CRON -->|queue:work --stop-when-empty| Q
    SF -.-> WA
```

## 2. Layering rule

```mermaid
flowchart LR
    R["routes<br/>middleware only"] --> C["controllers<br/>HTTP in, view or JSON out"] --> F["Form Requests<br/>validated() only"] --> S["services<br/>ALL business logic,<br/>DB::transaction"] --> M["Eloquent models<br/>bound queries"] --> D[("MySQL")]
    S --> X["service classes<br/>one per external API,<br/>never inside a transaction"]
    S --> J["queued jobs<br/>run by cron"]
```

## 3. Route groups (`laravel/routes`)

| Mount | Audience | Purpose |
| --- | --- | --- |
| `/admin/*` (`routes/admin.php`, `auth:admin`) | Admin, Manager | Login, catalogue, orders, shipments, coupons, CMS, customers, managers, permissions, reports, couriers, shipping, Meta tracking, audit logs |
| `/auth/*`, `/account/*` (`routes/web.php`, `auth:customer` for account) | Registered customer | Register, login, recovery, profile, addresses, own orders, wishlist |
| `/`, `/products`, `/product/{slug}`, `/category/{slug}`, `/search` | Public | Browsing and homepage CMS (Blade pages) |
| `/cart`, `/checkout`, `/api/cart/*`, `/api/coupons/validate`, `/api/checkout/*`, `/api/shipping/quote` | Public (rate limited, CSRF) | Cart, coupon preview, price preview, order placement |
| `/orders/lookup`, `/track-order` | Public (rate limited) | Guest order lookup, courier tracking |
| `/api/analytics/event` | Public | Meta events |
| `/api/webhooks/courier/{code}` | Courier (signature/token verified, no CSRF) | Inbound status updates |
| `/api/geography/*`, `/api/health`, `/sitemap.xml`, `/robots.txt` | Public | Division/district/upazila data, health, SEO |

## 4. Pages (`laravel/resources/views`)

```mermaid
flowchart LR
    subgraph Store["Storefront (Blade)"]
        H["/"]
        PL["/products"]
        PD["/product/slug"]
        CAT["/category/slug"]
        CA["/cart"]
        CH["/checkout"]
        TR["/track-order"]
        LK["/orders/lookup"]
        AU["/auth/login, /auth/register"]
        ACC["/account: profile, addresses, orders, wishlist"]
    end
    subgraph Admin["/admin (Blade)"]
        DBD["Dashboard"]
        OR["Orders"]
        CU["Customers"]
        CATL["Catalogue: products, categories"]
        MK["Marketing: coupons"]
        CMS["Content: homepage, campaigns"]
        RE["Reports"]
        SET["Settings: couriers, shipping, Meta tracking"]
        MG["Managers, Audit logs"]
    end
```

## 5. Security boundaries

- Secrets (`.env`: DB credentials, `APP_KEY`, courier/Meta/risk keys, SMTP) stay on the server, outside the web root; never in views, `@js()`, `VITE_*` variables or compiled assets.
- RBAC is enforced by guards, `can:` middleware, gates and policies (never only in Blade or Alpine.js).
- CSRF on every web form and JSON write; only signed courier webhooks are exempt.
- Every external call lives in a service class with timeouts; a provider failure never corrupts internal order state.
- Sensitive routes are rate limited (database cache store); uploads are content-validated and re-encoded, payment proofs live on the private disk; passwords are hashed with bcrypt.
- Daily `mysqldump` backup from cron, copied off the server.
