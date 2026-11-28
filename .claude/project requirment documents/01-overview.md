# System Overview

## 1. System Overview

The proposed system is a **Bangladesh-focused fashion and clothing e-commerce platform** designed to support online shopping, product management, order processing, manual payment verification, customer management, analytics, and courier shipment management.

The platform will support integration with courier services such as **Pathao** and **Steadfast** for shipment processing and order delivery.

The system consists of two primary interfaces:

1. **Customer Storefront**
2. **Admin / Manager Back-office**

---

## 1.0 Website Identity

The official identity of the website is fixed:

| Field | Value |
| --- | --- |
| Website / Brand Name | **Frabrilike** |
| Domain Name | **frabrilike.com** |
| Primary Website URL | **https://frabrilike.com** |

This is the only name the platform presents to customers. Placeholder names such as
"Fashion Store", "Clothing Store", "E-commerce Platform", or any other brand name must
never appear in customer-facing output, metadata, or email.

**Frabrilike** is used wherever the site name is shown — browser/page titles, the header
and footer, Open Graph and Twitter metadata, `Organization`/`WebSite` JSON-LD, and the
sender name and body of transactional email.

**frabrilike.com** is used wherever the domain or canonical URL is required — canonical
tags, `og:url`, `sitemap.xml`, `robots.txt`, absolute links in email, and the
"store's own domain" allowance in CMS `cta_url` validation (Section 13.13).

The identity is defined once in code and read from there, never re-typed per surface:

- `config/site.php` in the Laravel application (`name`, `domain`, `url`,
  `email_from_name`, `email_from_address`), read with `config('site.*')` from PHP and
  Blade. Small helpers (`site_url()` / `absolute_url()`, `page_title()`) wrap it for views.
- The canonical origin comes from `APP_URL` in `.env` (production:
  `https://frabrilike.com`), so a staging copy canonicalizes to itself rather than to
  production. Mail sender name/address come from the same config (`MAIL_FROM_NAME`,
  `MAIL_FROM_ADDRESS`).

---

## 1.1 Technology Stack

The following stack is fixed for this project. Implementation must follow it; do not introduce another database or backend framework unless absolutely required.

**Frontend**

- Laravel Blade templates, rendered on the server
- Tailwind CSS
- Alpine.js for small interactive pieces
- Vite runs only on the developer's machine to build CSS/JS; the compiled assets are deployed. No Node.js runs on the server.

**Backend**

- PHP 8.3
- Laravel 12
- Web routes for pages and forms, plus JSON endpoints where a page or an outside service (courier webhooks) needs them

**Database**

- MySQL 8 (MariaDB 10.6+ compatible), InnoDB, `utf8mb4` (not MongoDB)
- All database access goes through the Laravel application, using one database user whose credentials live only in the server's `.env`. The browser never talks to the database. Authorization (customer vs. admin/manager RBAC, per Section 5) is enforced in Laravel middleware, policies and gates per Section 5.15's authorization flow.

**Storage**

- The Laravel filesystem on the same server: a private disk for bKash payment screenshots and other sensitive uploads (served only through an authorized route), and the public disk for product and homepage images

**Hosting**

- One shared cPanel hosting plan in Bangladesh serves the site, the application and the database. It provides PHP, MySQL, SSH and cron, but no long-running processes, Redis or process supervisor. Queued and scheduled work runs from cron (`php artisan schedule:run`, database queue driver).

**SEO** (via Laravel + Blade)

- Server-side rendering of every public page
- Per-page `<title>`, meta description and other head tags set from the controller/view
- Dynamic product and category metadata
- Sitemap and robots.txt
- Canonical URLs
- Open Graph metadata
- JSON-LD structured data
- SEO-friendly URLs

All canonical URLs, sitemap entries, `robots.txt` references, Open Graph/Twitter URLs and
`Organization`/`WebSite` JSON-LD use the official identity in Section 1.0 —
**Frabrilike** on **frabrilike.com** — resolved from the shared site config, never hardcoded
per page.

The architecture must stay simple, scalable, and suitable for a production clothing e-commerce site — no speculative infrastructure beyond what this stack requires.

**Diagram:**

```mermaid
flowchart TB
    subgraph Clients["Browser"]
        Storefront["Customer Storefront<br/>(Blade HTML + Tailwind + Alpine.js)"]
        BackOffice["Admin / Manager Back-office<br/>(Blade HTML + Tailwind + Alpine.js)"]
    end

    subgraph Host["Shared cPanel host"]
        API["Laravel 12 (PHP 8.3)<br/>RBAC + business logic<br/>renders Blade pages"]
        DB[("MySQL 8")]
        Storage["Laravel filesystem<br/>(public: product images<br/>private: bKash screenshots)"]
        Cron["cron → schedule:run<br/>(database queue)"]
    end

    subgraph External["External Integrations"]
        Pathao["Pathao Courier API"]
        Steadfast["Steadfast Courier API"]
        Meta["Meta Conversions API"]
    end

    Storefront -->|"HTTPS pages, forms"| API
    BackOffice -->|"HTTPS pages, forms"| API
    Cron --> API
    API -->|"DB credentials in .env"| DB
    API --> Storage
    API --> Pathao
    API --> Steadfast
    API --> Meta

    Storefront -.->|"never direct access"| DB
    BackOffice -.->|"never direct access"| DB
```

---

## Requirements Index


| File | Sections | Covers |
| --- | --- | --- |
| [01-overview.md](01-overview.md) | 1, 1.1 | System overview, technology stack (this file) |
| [02-customer.md](02-customer.md) | 2.x | Customer storefront: optional registration, profile, login, password recovery, guest checkout and guest order lookup by Order Number + Phone Number (2.9), admin/manager account creation |
| [03-payment-order.md](03-payment-order.md) | 3.x | Payment methods (bKash, COD), order confirmation flow, failure handling — UI-level status narrative |
| [04-courier-shipment.md](04-courier-shipment.md) | 4.x | Courier selection, shipment creation, public Track Order feature (4.7, 4.14), courier service abstraction, failure handling |
| [05-admin-operations.md](05-admin-operations.md) | 5.1–5.9 | Catalogue, order, customer, content management; analytics and business reports |
| [06-rbac.md](06-rbac.md) | 5.10–5.19 | Role hierarchy (Admin/Manager), permission rules, complete permission matrix, database-seeded initial Admin |
| [07-order-state-machine.md](07-order-state-machine.md) | 5.21.x | **Authoritative** order/payment/shipment status enums and transition rules |
| [08-analytics-meta.md](08-analytics-meta.md) | 6.x | Meta Pixel + Conversions API (CAPI) integration |
| [09-fraud-risk-check.md](09-fraud-risk-check.md) | 7.x | Courier fraud / customer risk check feature |
| [10-coupon-discount.md](10-coupon-discount.md) | 8.x | Coupon / discount system: admin coupon management, checkout coupon application, discount calculation, usage limits, and integration with orders/payments/courier/analytics |
| [11-security-hardening.md](11-security-hardening.md) | 11.x | Cross-cutting security: rate limiting, DoS/DDoS mitigation, headers/CORS, input validation, auth/session security, payment security, dependency hygiene |
| [12-whatsapp-contact.md](12-whatsapp-contact.md) | 12.x | WhatsApp Click-to-Chat (`wa.me`) button on the product page — pre-filled message, stock-based button pairing, env-var config |
| [13-homepage-cms.md](13-homepage-cms.md) | 13.x | CMS-driven homepage: Homepage Section / Campaign data model, section types, automatic/manual product selection, campaign scheduling, Admin Homepage Builder, RBAC/SEO/analytics integration |

**Note:** Sections 2–4 and 5.1–5.9 use order/payment/shipment status names as UI display labels and narrative diagrams. [07-order-state-machine.md](07-order-state-machine.md) is the single authoritative source for the enforced enum values and valid transitions — implementation must follow that file, not the illustrative diagrams elsewhere.
