# 03 - Database ER Diagram

Source: the final schema of `backend/migrations/0001` to `0028`, as mapped to **MySQL 8 / InnoDB / utf8mb4** in `.claude/implementation specs/23-laravel-mysql-conversion.md` §4 (the Laravel migrations reproduce it). Only key columns are shown.
Types: `char36` = `char(36)` UUID, `varchar`/`text` strings, `tinyint` = boolean, `decimal` = `decimal(12,2)` money (never float), `datetime` = `datetime(6)` in UTC, `json` = MySQL `json`. Value sets are `varchar` + `CHECK` + a PHP backed enum; their values are listed in section 6.

## 1. Identity, RBAC and audit

```mermaid
erDiagram
    customers ||--o| users : "customer_id (CUSTOMER role only)"
    users ||--o{ users : "created_by"
    users ||--o{ user_permissions : "has"
    permissions ||--o{ user_permissions : "granted as"
    users ||--o{ sessions : "Laravel database sessions"
    users ||--o{ audit_logs : "actor_user_id"

    customers {
        char36 id PK
        varchar account_type "GUEST or REGISTERED"
        varchar full_name
        varchar phone_number UK "01[3-9]xxxxxxxx"
        varchar email
        varchar division
        varchar district
        varchar area_unit_name
        varchar ward_unit_name
        text detailed_address
    }
    users {
        char36 id PK
        varchar role "ADMIN, MANAGER, CUSTOMER"
        varchar user_identifier UK "admin and manager login"
        varchar phone_number UK "customer login"
        varchar password_hash
        char36 customer_id FK
        tinyint is_system_admin "only one allowed"
        tinyint is_active
        tinyint must_change_password
    }
    permissions {
        varchar key PK "e.g. order.confirm"
        varchar label
        varchar admin_tier
        varchar manager_tier "YES, ASSIGNED, NO"
        tinyint is_administrative
    }
    user_permissions {
        char36 id PK
        char36 user_id FK
        varchar permission_key FK
        char36 granted_by FK
    }
    sessions {
        varchar id PK "Laravel session id"
        char36 user_id FK "deleted on logout / revoke"
        int last_activity
    }
    audit_logs {
        char36 id PK
        varchar entity_type
        char36 entity_id
        varchar action
        json previous_value
        json new_value
        char36 actor_user_id FK
        varchar actor_type "USER or SYSTEM"
    }
```

## 2. Catalogue

```mermaid
erDiagram
    categories ||--o{ categories : "parent"
    categories ||--o{ products : "contains"
    products ||--o{ product_variants : "has"
    products ||--o{ product_images : "has"
    product_attributes ||--o{ product_attribute_values : "has"
    product_variants ||--o{ product_variant_values : "defined by"
    product_attribute_values ||--o{ product_variant_values : "used in"

    categories {
        char36 id PK
        varchar name
        varchar slug UK
        char36 parent_id FK "one level of nesting"
        varchar status
    }
    products {
        char36 id PK
        char36 category_id FK
        varchar name
        varchar slug UK
        varchar sku
        varchar status "ACTIVE or INACTIVE"
    }
    product_variants {
        char36 id PK
        char36 product_id FK
        varchar sku
        decimal price
        int stock_quantity
    }
    product_attributes {
        char36 id PK
        varchar name
        varchar type "SIZE, COLOUR, AGE_GROUP, OTHER"
    }
    product_attribute_values {
        char36 id PK
        char36 attribute_id FK
        varchar value
    }
    product_variant_values {
        char36 variant_id FK
        char36 attribute_value_id FK
    }
    product_images {
        char36 id PK
        char36 product_id FK
        varchar storage_path "public disk path"
    }
```

## 3. Orders, payment, shipment and coupons

```mermaid
erDiagram
    customers ||--o{ orders : "places"
    orders ||--|{ order_items : "contains"
    products ||--o{ order_items : "snapshot of"
    product_variants ||--o{ order_items : "snapshot of"
    orders ||--o| shipments : "1 to 1"
    orders ||--o{ order_status_history : "audit trail"
    couriers ||--o{ shipments : "courier code"
    shipments ||--o{ courier_requests : "API call log"
    shipments ||--o{ shipment_sync_events : "tracking sync"
    coupons ||--o{ orders : "applied to"
    coupons ||--o{ coupon_usages : "redeemed"
    orders ||--o| coupon_usages : "one per order"
    customers ||--o{ coupon_usages : "used by"
    coupons ||--o{ coupon_products : "limited to"
    coupons ||--o{ coupon_categories : "limited to"
    products ||--o{ coupon_products : "eligible"
    categories ||--o{ coupon_categories : "eligible"
    customers ||--o{ customer_risk_checks : "risk result cached"
    orders ||--o| customer_risk_checks : "one check per order"
    orders ||--o{ meta_event_log : "Meta CAPI events"
    users ||--o{ order_status_history : "actor"

    orders {
        char36 id PK
        varchar order_number UK
        char36 customer_id FK
        varchar payment_method "BKASH or COD"
        varchar order_status
        varchar payment_status
        decimal subtotal
        decimal discount_amount
        decimal shipping_amount
        decimal total_amount "= subtotal - discount + shipping"
        varchar shipping_zone_code
        char36 coupon_id FK
        varchar coupon_code "snapshot"
        varchar bkash_transaction_id UK
        varchar idempotency_key UK "prevents duplicate orders"
        varchar full_name "address snapshot"
        varchar district "address snapshot"
        text cancellation_reason
        char36 cancelled_by FK
    }
    order_items {
        char36 id PK
        char36 order_id FK
        char36 product_id FK
        char36 product_variant_id FK
        varchar product_name "snapshot"
        decimal unit_price "snapshot"
        int quantity
        decimal line_total
    }
    shipments {
        char36 id PK
        char36 order_id FK,UK
        varchar shipment_status
        varchar courier FK
        varchar courier_order_id
        varchar tracking_url
        decimal cod_amount
        text courier_error
        text return_reason
    }
    couriers {
        varchar code PK "PATHAO, STEADFAST"
        varchar adapter_key
        tinyint is_enabled
        tinyint supports_cancel
        json config
    }
    courier_requests {
        char36 id PK
        char36 shipment_id FK
        varchar operation "CREATE, DETAILS, TRACK, CANCEL"
        tinyint succeeded
        int http_status
    }
    shipment_sync_events {
        char36 id PK
        char36 shipment_id FK
    }
    order_status_history {
        char36 id PK
        char36 order_id FK
        varchar status_field "order, payment or shipment"
        varchar previous_status
        varchar new_status
        char36 actor_user_id FK
    }
    coupons {
        char36 id PK
        varchar code UK "case-insensitive"
        varchar discount_type
        decimal discount_value
        decimal minimum_order_amount
        datetime starts_at
        datetime expires_at
        int usage_limit
        int usage_count
        int per_customer_limit
        varchar customer_eligibility
        varchar product_eligibility
        varchar status
    }
    coupon_usages {
        char36 id PK
        char36 coupon_id FK
        char36 order_id FK,UK
        char36 customer_id FK
        decimal discount_amount
    }
    customer_risk_checks {
        char36 id PK
        char36 customer_id FK
        char36 order_id FK,UK
        varchar provider "BD Courier"
        int risk_score
        varchar risk_level
        int total_orders
        int returned_orders
        char36 checked_by FK
    }
    meta_event_log {
        char36 id PK
        char36 order_id FK
        varchar event_id "dedupe key"
        varchar event_name
    }
```

## 4. Shipping zones and geography

```mermaid
erDiagram
    shipping_zones ||--o{ shipping_zone_districts : "covers"
    shipping_zones ||--o{ shipping_rates : "priced by"
    users ||--o{ shipping_rates : "created_by"
    geo_divisions ||--o{ geo_districts : "has"
    geo_districts ||--o{ geo_upazilas : "has"
    courier_location_mappings }o--|| couriers : "Pathao and Steadfast city and zone ids"

    shipping_zones {
        char36 id PK
        varchar code UK "INSIDE_DHAKA, DHAKA_SUBURB, OUTSIDE_DHAKA"
        tinyint is_default "exactly one"
    }
    shipping_zone_districts {
        char36 zone_id FK
        varchar district
        tinyint metro_only
    }
    shipping_rates {
        char36 id PK
        char36 zone_id FK
        varchar strategy "FLAT, FREE, FREE_OVER_THRESHOLD"
        decimal flat_amount
        decimal free_over_amount
        datetime effective_from "history kept"
    }
    shipping_unmatched_districts {
        varchar district_key PK
        int occurrences
    }
    geo_divisions {
        char36 id PK
        varchar name
    }
    geo_districts {
        char36 id PK
        varchar name
    }
    geo_upazilas {
        char36 id PK
        varchar name
    }
    courier_location_mappings {
        varchar level "DIVISION, DISTRICT, UPAZILA"
        varchar courier_code
    }
```

## 5. Homepage CMS and reporting

```mermaid
erDiagram
    campaigns ||--o{ homepage_sections : "optional link"
    campaigns ||--o{ campaign_products : "features"
    campaigns ||--o{ campaign_categories : "features"
    homepage_sections ||--o{ homepage_section_products : "shows"
    homepage_sections ||--o{ homepage_section_categories : "shows"
    products ||--o{ campaign_products : ""
    products ||--o{ homepage_section_products : ""
    categories ||--o{ campaign_categories : ""
    categories ||--o{ homepage_section_categories : ""
    users ||--o{ report_exports : "requested_by"

    campaigns {
        char36 id PK
        varchar status "DRAFT, ACTIVE, DISABLED"
    }
    homepage_sections {
        char36 id PK
        varchar type
        varchar status
        char36 campaign_id FK
    }
    report_daily_sales {
        date day "Dhaka day rollup"
    }
    report_exports {
        char36 id PK
        char36 requested_by FK
    }
```

## 6. Value sets (varchar + CHECK + PHP backed enum)

| Value set | Values |
| --- | --- |
| `user_role` | ADMIN, MANAGER, CUSTOMER |
| `account_type` | GUEST, REGISTERED |
| `order_status` | PENDING_CONFIRMATION, COD_VERIFICATION_PENDING, CONFIRMED, PROCESSING, DELIVERED, CANCELLED, RETURNED |
| `payment_method` | BKASH, COD |
| `payment_status` | PENDING_VERIFICATION, PAID_VERIFIED, REJECTED, PENDING_COLLECTION, PAID_COLLECTED |
| `shipment_status` | NOT_CREATED, CREATING, CREATED, SHIPPED, IN_TRANSIT, OUT_FOR_DELIVERY, DELIVERED, CREATION_FAILED, DELIVERY_FAILED, RETURNED |
| `discount_type` | PERCENTAGE, FIXED_AMOUNT |
| `coupon_status` | DRAFT, ACTIVE, DISABLED |
| `risk_level` | LOW, MEDIUM, HIGH, UNKNOWN, CHECK_FAILED |
| `section_type` | HERO, CATEGORY_GRID, PRODUCT_CAROUSEL, CAMPAIGN_BANNER, PROMO_BANNER, CUSTOM_CONTENT |

## 7. Integrity rules worth knowing

- `orders.idempotency_key` unique: a double-clicked checkout cannot create two orders.
- `orders.bkash_transaction_id` unique: one bKash transaction cannot pay two orders.
- `shipments.order_id` unique: one shipment per order (no duplicate shipments).
- `coupon_usages.order_id` unique: one coupon redemption per order.
- `orders_total_composition_check`: `total = subtotal - discount + shipping`.
- `order_items` stores name and price snapshots, so later catalogue edits never change past orders.
- Only one `is_system_admin` user can exist (unique index on the generated `system_admin_flag` column).
- MySQL has no partial unique indexes: one primary image per product, one default shipping zone, one active cart per customer, one live one-time code, applied sync events and Purchase-once-per-pixel all use a stored generated column (`NULL` when the rule does not apply) plus a `UNIQUE` key (spec 23 §4.2).
- `shipments.status_sequence` is a stored generated column computed from `shipment_status` (no trigger).
- Status columns on `orders`/`shipments` are written only by `OrderStateMachine`, enforced by a `BEFORE UPDATE` trigger (or the application fallback where the host forbids triggers, spec 12).
