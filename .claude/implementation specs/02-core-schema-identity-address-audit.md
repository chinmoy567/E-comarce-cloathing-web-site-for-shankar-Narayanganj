# 02 — Core Schema: Identity, Role Enum, Bangladesh Address Model, Audit Log

## Goal

After this slice the database holds the identity and audit foundation every later slice depends on: one `users` table covering Admin, Manager, and registered Customer accounts under a database-constrained role enum; one `customers` table that stores registered customers and guest customer references identically; the shared Bangladesh address model with its rural/metropolitan discriminators; the permission catalogue and per-user permission grants; and an append-only audit log. No endpoint is added — this is schema plus Eloquent model/enum/service layer only, so that specs 03 onward have a single, correct place to read and write identity, address, and audit data.

## Requirement references

- `06-rbac.md` §5.19 — role field is a fixed, database-constrained set of exactly `ADMIN`, `MANAGER`, `CUSTOMER`; `SUPER_ADMIN`/`STAFF` must not be insertable; customer auth domain stays distinct from back-office roles; a guest customer reference holds no role at all.
- `06-rbac.md` §5.12.3 — the seeded Admin carries a system-level designation (`is_system_admin`) marking it protected.
- `06-rbac.md` §5.16 — the authoritative permission-key list (`payment.verify`, `payment.reject`, `payment.review`, `order.confirm`, `order.cancel`, `shipment.create`, `courier.manage`, `courier.select`, `user.manager.create`, `user.manager.update`, `user.manager.delete`, `role.manage`, `permission.assign`).
- `06-rbac.md` §5.18 — the complete permission matrix and its `Yes` / `Assigned` / `No` values, which this slice stores as seed data.
- `06-rbac.md` §5.15 rule 10, §5.21.11 (`07-order-state-machine.md`) — every status change and permission-changing action is audited with previous value, new value, timestamp, acting user, and reason.
- `02-customer.md` §2.1 — registered customers identified by unique mobile phone number; password hashed, never plaintext.
- `02-customer.md` §2.2 — required profile fields: full name, mobile, email (optional), Division, District, Upazila/Thana, Union/Ward, detailed address, postal code (optional). Upazila/Thana and Union/Ward are **one field each with a type discriminator**, not two fields each.
- `02-customer.md` §2.9.4 — a guest order creates or reuses a customer record keyed by phone number, holding name/phone/email/address, marked `GUEST` vs `REGISTERED`, with no password or auth identity.
- `05-admin-operations.md` §5.7 — registered customers and guest references are the same kind of record, distinguished by an account-type field.
- `09-fraud-risk-check.md` §7.6 — risk-check cache is keyed by the phone-number-keyed customer record, which must resolve identically for guest and registered.
- `10-coupon-discount.md` §8.8 — per-customer coupon limits key off the same customer record for both guest and registered.
- `11-security-hardening.md` §11.7 — passwords hashed with `bcrypt` or `argon2`.
- Spec 23 §4 — PostgreSQL → MySQL type and index mapping used below.
- Skills: `database` §1 (`snake_case`, conventions), §2.2 (role constrained at database level), §2.4 (audit tables append-only), §3 (shared address model; one field each with a discriminator), §5 (migrations).

## Depends on

- **01** — Laravel migrations, layering, `snake_case`/`decimal(12,2)`/UUID `id`/`created_at`/`updated_at` conventions, the MySQL connection.

## Scope

**In scope**

- The `role` column (`varchar` + `CHECK` + `App\Enums\UserRole`) and the `users` table (Admin/Manager/registered-Customer login identities).
- `customers` table (registered customers **and** guest references) with the shared address columns and discriminators.
- `permissions` catalogue table seeded from the §5.16 key list and §5.18 matrix defaults.
- `user_permissions` grant table for the `Assigned`-tier permissions.
- `audit_logs` append-only table.
- PHP backed enums in `app/Enums/` mirroring every database value set, in one location.
- Eloquent models (`User`, `Customer`, `Permission`, `UserPermission`, `AuditLog`) and services for reading/writing users, customers, permission grants, and appending audit entries.
- One documented transaction convention (`DB::transaction()`, with `lockForUpdate()` where a row must be locked) so later slices' multi-statement atomic operations have one mechanism.

**Out of scope / deferred**

- The system-Admin seeder and admin/customer login routes — deferred to spec **03**.
- Permission *enforcement* middleware — deferred to spec **03**.
- Manager account management endpoints — deferred to spec **03**.
- Customer registration/login/profile endpoints — deferred to spec **08**.
- Orders, payments, shipments, products, coupons, CMS — deferred to their own specs.
- `customer_risk_checks` — deferred to spec **16**.

## Database changes

Migration file: `database/migrations/2026_12_01_000100_create_identity_tables.php`

### Value sets (enums)

MySQL has no named enum types. Each value set is a `varchar(32)` column with a `CHECK (col IN (...))` constraint, plus a PHP backed enum used as the Eloquent cast:

```php
// app/Enums/UserRole.php
enum UserRole: string { case ADMIN = 'ADMIN'; case MANAGER = 'MANAGER'; case CUSTOMER = 'CUSTOMER'; }
// AccountType: GUEST, REGISTERED      AreaUnitType: UPAZILA, THANA
// WardUnitType: UNION, WARD          PermissionTier: YES, ASSIGNED, NO
```

```php
$table->string('role', 32);
// after the table is created:
DB::statement("ALTER TABLE users ADD CONSTRAINT users_role_check CHECK (role IN ('ADMIN','MANAGER','CUSTOMER'))");
```

The database `CHECK` (enforced by MySQL ≥ 8.0.16 and MariaDB ≥ 10.2) satisfies `06-rbac.md` §5.19's requirement that an invalid role value cannot be inserted "whether by application error or direct database access." `SUPER_ADMIN` and `STAFF` are absent by construction.

### `users`

Back-office and registered-customer login identities.

| Column | Type | Null | Default | Notes |
| --- | --- | --- | --- | --- |
| `id` | `char(36)` | NOT NULL | UUID set by `HasUuids` | PK |
| `role` | `varchar(32)` | NOT NULL | — | §5.19; `CHECK` + `UserRole` cast |
| `user_identifier` | `varchar(64)` | NULL | — | Admin/Manager login User ID (§2.8); NULL for customers |
| `phone_number` | `varchar(20)` | NULL | — | Registered-customer login identity (§2.1, §2.4); NULL for Admin/Manager |
| `email` | `varchar(255)` | NULL | — | Used for password recovery (§2.5) |
| `password_hash` | `varchar(255)` | NOT NULL | — | bcrypt only (§11.7); model `getAuthPassword()` returns it |
| `customer_id` | `char(36)` | NULL | — | FK → `customers(id)` ON DELETE RESTRICT; set only when `role = 'CUSTOMER'` |
| `is_system_admin` | `tinyint(1)` | NOT NULL | `0` | §5.12.3 protected seeded Admin |
| `system_admin_flag` | `tinyint` | — | generated | `GENERATED ALWAYS AS (IF(is_system_admin, 1, NULL)) STORED`; see below |
| `is_active` | `tinyint(1)` | NOT NULL | `1` | Deactivation (§5.14 Rule 2) |
| `must_change_password` | `tinyint(1)` | NOT NULL | `0` | §2.7 "password must be changed on first login" |
| `last_login_at` | `datetime(6)` | NULL | — | UTC |
| `created_by` | `char(36)` | NULL | — | FK → `users(id)` |
| `created_at` / `updated_at` | `datetime(6)` | NOT NULL | `CURRENT_TIMESTAMP(6)` | UTC |

Constraints and indexes:

- `UNIQUE (user_identifier)` — MySQL allows many `NULL`s in a unique index, so no partial index is needed.
- `UNIQUE (phone_number)` — enforces §2.1 "cannot create multiple accounts using the same mobile phone number."
- `UNIQUE (customer_id)` — one login identity per customer record, which is what makes §2.9.8's guest→registered association single-valued.
- `CHECK` — an `ADMIN`/`MANAGER` row has `user_identifier IS NOT NULL` and `customer_id IS NULL`; a `CUSTOMER` row has `phone_number IS NOT NULL` and `customer_id IS NOT NULL`. This is the schema-level expression of §5.19's "a customer role value must never grant access to any Admin/Manager back-office function."
- `CHECK (NOT is_system_admin OR role = 'ADMIN')`.
- At most one `is_system_admin` row: `UNIQUE (system_admin_flag)` on the stored generated column (`NULL` for every non-system-admin row, so only the one system Admin competes for the key). This replaces PostgreSQL's `UNIQUE ((true)) WHERE is_system_admin` and is what makes §5.12.2's idempotent seed safe under concurrency. The generated column is never written by the application (`$guarded`).
- Index on `role`.

### `customers`

Holds registered customers **and** guest references (§2.9.4, §5.7). One row per phone number.

| Column | Type | Null | Default | Notes |
| --- | --- | --- | --- | --- |
| `id` | `char(36)` | NOT NULL | UUID | PK |
| `account_type` | `varchar(32)` | NOT NULL | `'GUEST'` | §2.9.4 discriminator; `CHECK` + `AccountType` cast |
| `full_name` | `varchar(255)` | NOT NULL | — | §2.2 |
| `phone_number` | `varchar(20)` | NOT NULL | — | Bangladesh mobile, normalized (see below) |
| `email` | `varchar(255)` | NULL | — | Optional (§2.2, §2.9.2) |
| `division` | `varchar(100)` | NOT NULL | — | §2.2 |
| `district` | `varchar(100)` | NOT NULL | — | §2.2 |
| `area_unit_type` | `varchar(32)` | NOT NULL | — | UPAZILA vs THANA discriminator (§2.2 note) |
| `area_unit_name` | `varchar(150)` | NOT NULL | — | The Upazila/Thana value |
| `ward_unit_type` | `varchar(32)` | NOT NULL | — | UNION vs WARD discriminator (§2.2 note) |
| `ward_unit_name` | `varchar(150)` | NOT NULL | — | The Union/Ward value |
| `detailed_address` | `text` | NOT NULL | — | §2.2 |
| `postal_code` | `varchar(20)` | NULL | — | Optional (§2.2) |
| `created_at` / `updated_at` | `datetime(6)` | NOT NULL | `CURRENT_TIMESTAMP(6)` | UTC |

Constraints and indexes:

- `UNIQUE (phone_number)` — this is the single fact that lets customer-record reuse, the risk-check cache, and the guest per-customer coupon limit all work off one row (§2.9.4, §7.6, §8.8).
- `CHECK (phone_number REGEXP '^01[3-9][0-9]{8}$')` — the normalized Bangladesh mobile format (see assumption 1). `REGEXP` is accepted by both MySQL 8 and MariaDB.
- Index on `account_type`.

**One address, two naming conventions.** `area_unit_type`/`area_unit_name` is *one* field with a discriminator, and likewise `ward_unit_type`/`ward_unit_name` — not four independent fields (§2.2 note, `database` skill §3). The courier adapters in spec 14 map these to each provider's own schema; nothing else in the system reinterprets them.

**No separate guest address table.** §2.9.2 and the `database` skill §3 both forbid a reduced schema for guests; guest and registered orders read the same columns, so admin views and courier mapping behave identically.

### `permissions`

The authoritative catalogue, seeded by `database/seeders/PermissionSeeder.php` (idempotent `upsert` on `key`, run by `db:seed` and by the migration's companion seeder call) from `06-rbac.md` §5.16 and §5.18.

| Column | Type | Null | Notes |
| --- | --- | --- | --- |
| `key` | `varchar(64)` | NOT NULL | PK, e.g. `order.confirm` |
| `label` | `varchar(150)` | NOT NULL | The §5.18 matrix row name |
| `admin_tier` | `varchar(16)` | NOT NULL | `CHECK IN ('YES','ASSIGNED','NO')`; always `YES` in the current matrix |
| `manager_tier` | `varchar(16)` | NOT NULL | `YES` / `ASSIGNED` / `NO` per §5.18 |
| `is_administrative` | `tinyint(1)` | NOT NULL | §5.17 operational vs administrative split |

Seed rows — one per §5.18 matrix row, using the permission keys from §5.16, §8.19, and §13.14. The `manager_tier` column is a verbatim transcription of the §5.18 table; if the two ever disagree, §5.18 wins and this seed is corrected.

| key | label | manager_tier |
| --- | --- | --- |
| `dashboard.view` | Dashboard View | YES |
| `analytics.view` | Analytics View | ASSIGNED |
| `audit.view` | Audit Log View | ASSIGNED |
| `product.create` | Product Create | YES |
| `product.update` | Product Update | YES |
| `product.delete` | Product Delete | ASSIGNED |
| `category.manage` | Category Management | YES |
| `product.image.manage` | Product Image Management | YES |
| `product.attribute.manage` | Size / Colour Management | YES |
| `product.variant.manage` | Variant Management | YES |
| `product.price.manage` | Price Management | YES |
| `inventory.manage` | Inventory Management | YES |
| `product.visibility.manage` | Product Visibility | YES |
| `order.view` | Order View | YES |
| `order.update` | Order Update | ASSIGNED |
| `order.confirm` | Order Confirmation | YES |
| `order.cancel` | Order Cancellation | ASSIGNED |
| `payment.view` | bKash Payment View | YES |
| `payment.verify` | bKash Payment Verification | YES |
| `payment.reject` | bKash Payment Rejection | YES |
| `payment.review` | Payment Resubmission Review | YES |
| `order.cod.confirm` | COD Order Confirmation | YES |
| `customer.view` | Customer View | YES |
| `customer.update` | Customer Update | ASSIGNED |
| `customer.risk.check` | Customer Risk Check | YES |
| `shipment.view` | Shipment View | YES |
| `shipment.create` | Shipment Creation | YES |
| `courier.select` | Courier Selection | YES |
| `shipment.track` | Shipment Tracking | YES |
| `shipment.retry` | Shipment Retry | YES |
| `shipment.courier.change` | Change Courier | YES |
| `courier.manage` | Courier Configuration | ASSIGNED |
| `cms.manage` | CMS Management | ASSIGNED |
| `user.manager.create` | Manager Create | NO |
| `user.manager.update` | Manager Update | NO |
| `user.manager.delete` | Manager Delete | NO |
| `permission.assign` | Manager Permission Assignment | NO |
| `role.manage` | Role Management | NO |
| `permission.manage` | Permission Management | NO |
| `system.configure` | System Configuration | NO |
| `rbac.configure` | RBAC Configuration | NO |
| `coupon.view` | Coupon View | YES |
| `coupon.create` | Coupon Create | ASSIGNED |
| `coupon.update` | Coupon Update | ASSIGNED |
| `coupon.status` | Coupon Activate/Deactivate | ASSIGNED |
| `coupon.delete` | Coupon Delete/Archive | ASSIGNED |
| `coupon.usage.view` | Coupon Usage View | YES |

`is_administrative = true` for `user.manager.*`, `role.manage`, `permission.assign`, `permission.manage`, `system.configure`, `rbac.configure` (§5.17); `false` for the rest.

`courier.manage` and `courier.select` are two separate rows and must stay separate (§5.16's explicit disambiguation).

### `user_permissions`

Grants of `ASSIGNED`-tier permissions to Manager accounts.

| Column | Type | Null | Notes |
| --- | --- | --- | --- |
| `id` | `char(36)` | NOT NULL | PK |
| `user_id` | `char(36)` | NOT NULL | FK → `users(id)` ON DELETE CASCADE |
| `permission_key` | `varchar(64)` | NOT NULL | FK → `permissions(key)` ON DELETE RESTRICT |
| `granted_by` | `char(36)` | NOT NULL | FK → `users(id)` |
| `granted_at` | `datetime(6)` | NOT NULL | `CURRENT_TIMESTAMP(6)` |

- `UNIQUE (user_id, permission_key)` — a grant is idempotent by construction.

### `audit_logs`

Append-only (`database` skill §2.4).

| Column | Type | Null | Notes |
| --- | --- | --- | --- |
| `id` | `char(36)` | NOT NULL | PK |
| `entity_type` | `varchar(64)` | NOT NULL | e.g. `order`, `payment`, `shipment`, `user`, `coupon` |
| `entity_id` | `char(36)` | NULL | Nullable for system-level events |
| `action` | `varchar(64)` | NOT NULL | e.g. `status_change`, `permission_grant` |
| `previous_value` | `json` | NULL | §5.21.11 "previous status" |
| `new_value` | `json` | NULL | §5.21.11 "new status" |
| `reason` | `text` | NULL | §5.21.11 "reason where applicable" |
| `actor_user_id` | `char(36)` | NULL | FK → `users(id)`; NULL means a system/courier-sync actor |
| `actor_type` | `varchar(16)` | NOT NULL | `CHECK IN ('USER','SYSTEM')` |
| `request_id` | `varchar(64)` | NULL | Correlates to spec 01's request ID |
| `created_at` | `datetime(6)` | NOT NULL | `CURRENT_TIMESTAMP(6)` |

- Index on `(entity_type, entity_id, created_at DESC)`.
- No `UPDATE`/`DELETE` path exists in application code. `App\Services\Audit\AuditLogger` exposes `append()` and read methods only. The `AuditLog` model has no `updated_at` (`const UPDATED_AT = null`) and throws from its `updating`/`deleting` model events, so even an accidental `$log->save()` on an existing row fails.
- The PostgreSQL `security_events` view (spec 04) becomes the Eloquent scope `AuditLog::securityEvents()`.

## Backend work

No HTTP routes are added in this slice.

### Enums and value objects (`app/Enums/`, `app/Support/`)

One backed enum per value set, mirroring the database exactly, used as Eloquent casts by every later spec: `UserRole`, `AccountType`, `AreaUnitType`, `WardUnitType`, `PermissionTier`, and `PermissionKey` (a string-backed enum of the 47 seeded keys above). Later specs use `PermissionKey::ORDER_CONFIRM->value` (or the string in `can:` middleware, checked by a test against the enum) rather than typing permission strings ad hoc.

```php
// app/Support/CustomerAddress.php
final readonly class CustomerAddress {
    public function __construct(
        public string $division,
        public string $district,
        public AreaUnitType $areaUnitType,   // UPAZILA | THANA
        public string $areaUnitName,
        public WardUnitType $wardUnitType,   // UNION | WARD
        public string $wardUnitName,
        public string $detailedAddress,
        public ?string $postalCode,
    ) {}
}
// Customer model: id, account_type (AccountType), full_name, phone_number, email, + the address columns
```

### Models and services

- `app/Support/Phone.php` — `Phone::normalize(string $input): string` and `Phone::isValid(string $input): bool`. Every phone value anywhere in the system passes through this before storage or lookup, so record reuse, the risk-check cache key, and the per-customer coupon key all agree on one canonical form (§2.9.4, §7.6, §8.8).
- Password hashing — Laravel `Hash` (bcrypt, `BCRYPT_ROUNDS=12`). `Hash::make()` / `Hash::check()` are called only from the auth services (§11.7, §2.1).
- Transactions — `DB::transaction(fn () => ..., attempts: 3)`. Every later multi-statement atomic operation — order creation, stock decrement, coupon usage, shipment/order cascade (§3, §5.1, §8.25, §5.21.6) — runs inside one `DB::transaction()` on the single MySQL connection, using `lockForUpdate()` for rows it must serialize on. See assumption 3.
- `App\Models\User` — scopes `byUserIdentifier()`, `byPhone()`, `managers()`; `App\Services\Staff\UserService` — `create`, `update`, `listManagers` (paginated).
- `App\Models\Customer` + `App\Services\Customers\CustomerService` — `findByPhone`, `createGuestReference`, `upsertByPhone` (`Customer::upsert()` / `INSERT ... ON DUPLICATE KEY UPDATE` on `phone_number`), `promoteToRegistered`, `updateAddress`, `list` (paginated).
- `App\Services\Auth\PermissionService` — `listAll`, `grantsFor(User)`, `grant`, `revoke`.
- `App\Services\Audit\AuditLogger` — `append(array $entry)`, `forEntity(string $type, string $id, int $pageSize)`. No update or delete method exists.

### Error cases

| Case | Error | Status |
| --- | --- | --- |
| Insert a customer whose phone already exists | `Conflict` `CUSTOMER_PHONE_EXISTS` (from `UniqueConstraintViolationException`, MySQL 1062) | 409 |
| Insert a user whose `user_identifier` or `phone_number` already exists | `Conflict` `USER_IDENTIFIER_EXISTS` / `USER_PHONE_EXISTS` | 409 |
| Grant a permission key not in `permissions` | `ValidationFailed` `UNKNOWN_PERMISSION` | 400 |
| Attempt a second `is_system_admin` row | `Conflict` `SYSTEM_ADMIN_EXISTS` | 409 |

## Frontend work

None. This slice is schema, models and services only.

## Security requirements

- `password_hash` holds only bcrypt output; no code path stores or logs a plaintext password, and `password_hash` is in the `User` model's `$hidden` so it never appears in serialized output or views (§2.1, §11.7, §5.12.1 items 6–8).
- `users.role` is constrained by a database `CHECK`, so a direct/raw write of `SUPER_ADMIN` or `STAFF` is rejected by the database, not merely by application code (§5.19, `database` skill §2.2).
- A guest `customers` row has no `users` row, therefore no role and no session — guest flows are gated by submitted-field validation, never by RBAC (§5.19 final paragraph).
- `is_system_admin` is set only by `SystemAdminSeeder` (spec 03) and by nothing else; it is not in any model's `$fillable`.
- Audit log is append-only by construction: `AuditLogger` exposes no update/delete and the model refuses updates/deletes (§5.15 rule 10, §5.21.11, `database` skill §2.4).
- Every table is reached only through the Laravel application's own MySQL user; authorization is enforced in Laravel, never by database users or grants per customer (`01-overview.md` §1.1).
- PII (phone, address) is never copied into `audit_logs` payloads beyond the specific field actually changed (`database` skill §4).

## Data integrity / idempotency

- `UNIQUE (customers.phone_number)` makes "create or reuse the guest customer reference" (§2.9.4) a single `INSERT ... ON DUPLICATE KEY UPDATE` rather than a check-then-insert race — two concurrent guest checkouts from the same phone number cannot create two customer rows.
- `UNIQUE (users.phone_number)` enforces §2.1's one-account-per-mobile rule at the database level.
- `UNIQUE (users.customer_id)` prevents §2.9.8's guest→registered promotion from attaching two login identities to one customer record.
- The unique generated `system_admin_flag` column makes the seeder in spec 03 idempotent and concurrency-safe (§5.12.2) without relying on the seeder's own check.
- `UNIQUE (user_permissions.user_id, permission_key)` makes a repeated grant a no-op rather than a duplicate row.

## Acceptance criteria

1. `php artisan migrate` applies the identity migration and `db:seed --class=PermissionSeeder` seeds the catalogue; re-running both changes nothing.
2. `INSERT INTO users (role, ...) VALUES ('SUPER_ADMIN', ...)` executed directly against the database fails with a check-constraint violation (MySQL error 3819). The same holds for `'STAFF'`.
3. Inserting two `customers` rows with the same `phone_number` fails on the unique constraint.
4. Inserting a `customers` row with `phone_number = '0171234567'` (9 digits) fails the `CHECK`; `'01712345678'` succeeds.
5. Inserting a second row with `is_system_admin = 1` fails on the `system_admin_flag` unique index.
6. Inserting a `users` row with `role = 'CUSTOMER'` and `customer_id IS NULL` fails the `CHECK`; a row with `role = 'ADMIN'` and a non-null `customer_id` also fails.
7. `SELECT count(*) FROM permissions` returns 47, and `SELECT manager_tier FROM permissions WHERE key = 'cms.manage'` returns `ASSIGNED`, `'order.confirm'` returns `YES`, `'user.manager.create'` returns `NO`.
8. `SELECT count(*) FROM permissions WHERE key IN ('courier.manage','courier.select')` returns 2 with different `manager_tier` values (`ASSIGNED`, `YES`).
9. `Phone::normalize('+8801712345678')`, `Phone::normalize('8801712345678')`, and `Phone::normalize('01712345678')` all return `'01712345678'`.
10. `CustomerService::upsertByPhone` called twice concurrently (two connections) with the same phone number yields exactly one row.
11. `AuditLogger` has no method that updates or deletes a row (verified by reflection), and `AuditLog::first()->update([...])` throws.
12. `DB::transaction()` rolls back every statement when the callback throws — verified by inserting a customer then throwing, and confirming no row exists.

## Tests required

Per the `test` skill §2 (RBAC storage) and the `database` skill §2:

1. **Role enum constraint at the data layer** (§5.19) — attempt a direct write of `SUPER_ADMIN` and of `STAFF`; assert the database rejects both, not just application validation. This is the `test` skill's explicitly named "Role enum constraint" case.
2. **One account per mobile number** (§2.1) — a second `users` row with the same `phone_number` is rejected.
3. **One customer record per phone number** (§2.9.4) — concurrent `upsertByPhoneNumber` calls produce one row; this is the rule that makes guest order history, risk-check caching, and per-customer coupon limits coherent.
4. **Customer/admin domain separation** (§5.19) — a `CUSTOMER` row cannot exist without `customer_id`; an `ADMIN`/`MANAGER` row cannot carry one.
5. **Single system admin** (§5.12.3, §5.12.2) — the generated-column unique index rejects a second `is_system_admin` row.
6. **Permission catalogue matches §5.18** — assert the seeded `manager_tier` for every one of the 47 rows against a table transcribed from the PRD, so a drift between code and the matrix fails a test rather than shipping.
7. **`courier.manage` ≠ `courier.select`** (§5.16) — both exist, with the documented differing tiers.
8. **Address discriminators persist** (§2.2) — a customer stored with `area_unit_type = 'THANA'` reads back as `THANA`, not coerced to `UPAZILA`.
9. **Audit append-only** (§5.15 rule 10) — the audit logger exposes no mutation path and the model refuses updates, and an appended row round-trips `previous_value`/`new_value`/`actor`/`reason`.
10. **Transaction rollback** — `DB::transaction()` leaves no partial writes when the callback throws (and the tables are InnoDB, verified in the test). This is the helper every later atomic rule depends on, so it is tested once here rather than per feature.

## Open questions / assumptions

1. **Bangladesh phone format.** `02-customer.md` §2.9.3 step 2 requires "Bangladesh phone number format validation" but never defines the format. *Assumption:* the canonical stored form is the 11-digit local format `01[3-9]XXXXXXXX`; inputs in `+880…` or `880…` form are normalized to it before storage or lookup. This must be exactly one helper (`Phone::normalize`), because three separate features — record reuse, the risk cache key, and the coupon per-customer key (§2.9.4, §7.6, §8.8) — silently depend on two phone strings comparing equal.
2. **Division/District/Upazila reference data.** §2.2 and §2.9.3 step 3 require "address structure validation (Division/District/Upazila-Thana/Union-Ward consistency)" but no PRD supplies a geography dataset or says where one comes from. *Assumption:* store these as free text with presence/length validation in this slice, and treat true hierarchical consistency validation as a spec-08 concern once a geography source is chosen. **Flagged:** without a reference dataset, "consistency" cannot be enforced beyond non-empty strings, and courier address mapping (spec 14) may need the dataset the courier itself publishes.
3. **Transaction mechanism — DECIDED, not open.** Order creation, stock decrement, and coupon usage all require genuine multi-statement transactions (§3, §5.1, §8.25). Laravel's single MySQL connection per request supports them directly: **`DB::transaction()` on InnoDB tables**, with `lockForUpdate()` where rows must be serialized and the retry `attempts` argument for deadlocks. Business logic stays in PHP services (no stored procedures), keeping "the Laravel application is the business-logic authority" (CLAUDE.md §3) in one language.

   **Consequence — short transactions on a shared server.** PHP opens one connection per request and closes it at the end, so there is no pool to size. Shared MySQL servers do cap connections per user, so every transaction is kept short: no outbound HTTP call (courier, Meta, risk, SMTP) is made inside `DB::transaction()`. `innodb_lock_wait_timeout` (default 50 s) bounds a stuck lock; the services set a lower per-session value where they lock rows. Specs 11–15 assume this convention is used consistently; no slice opens a second connection.
4. **Admin/Manager email.** §2.8 lists only User ID and Password for Manager accounts, and §2.5's password recovery is customer-only and email-based. *Assumption:* `users.email` stays nullable and Admin/Manager accounts have no self-service password recovery in v1; an Admin resets a Manager's password through Manager Update (spec 03). **Flagged:** the PRDs define no recovery path for a locked-out Admin.
5. **Permission count.** The 47 rows above are the §5.18 matrix rows plus §13.14's confirmation that `cms.manage` is the existing key (not a new one). §5.16 says implementation "must not invent additional permission keys beyond this table without updating both" — the extra keys here (`dashboard.view`, `product.*`, `order.view`, etc.) are not inventions: they are §5.18 matrix rows that the shorter table did not need to disambiguate. If a reviewer wants that table to list all 47, that is a PRD edit, not an implementation change.
