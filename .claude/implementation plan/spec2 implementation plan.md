# Spec 02 — Core Schema: Identity, Role Enum, Bangladesh Address Model, Audit Log

## Context

Builds the Laravel/MySQL version of the identity and audit foundation: `users`, `customers`, `permissions` (seeded, 47 rows), `user_permissions`, `audit_logs`, plus the PHP backed enums and the services every later slice uses. **No HTTP routes are added** — this slice is schema + models + enums + services.

Spec: `.claude/implementation specs/02-core-schema-identity-address-audit.md`. Schema mapping: spec 23 §4. Reference implementation: `backend/migrations/0002_identity_address_audit.sql`, `geography_and_courier_mapping.sql`, `0025_account_verification.sql`.

### Decisions carried forward

- **Password hashing uses bcrypt at cost 12** (`BCRYPT_ROUNDS=12`), so imported Node bcrypt hashes verify after the `$2b$`→`$2y$` prefix rewrite (spec 23 §5.3).
- **Permission matrix verified.** All 47 rows of `06-rbac.md` §5.18 are transcribed into `PermissionSeeder`; §5.18 wins if they ever disagree.
- **`users.email` stays nullable.** Admin/Manager have no self-service recovery; an Admin resets a Manager via Manager Update (spec 03).
- **Geography.** The final schema includes `geo_divisions`, `geo_districts`, `geo_upazilas` and the `customers.division_id/district_id/upazila_id` chain (from `geography_and_courier_mapping.sql`); the Laravel migration creates them in this slice so imported customers fit, and `GeographySeeder` loads the dataset.

---

## Approach

### Step 1 — Migration (`database/migrations/2026_12_01_000100_create_identity_tables.php`)

1. `customers` (before `users`): UUID `char(36)` PK, `account_type` `varchar(32)` + `CHECK`, paired discriminators, `UNIQUE (phone_number)`, `CHECK (phone_number REGEXP '^01[3-9][0-9]{8}$')`, geography FKs (composite FKs to `(id, division_id)` / `(id, district_id)`), `datetime(6)` UTC timestamps.
2. `users`: `role` `varchar(32)` + `CHECK IN ('ADMIN','MANAGER','CUSTOMER')`; plain `UNIQUE` on `user_identifier`, `phone_number`, `customer_id` (MySQL allows many NULLs); `system_admin_flag` stored generated column + `UNIQUE`; `users_role_shape` and `users_system_admin_is_admin` CHECKs; `email_verified_at`.
3. `permissions` (`key varchar(64)` PK), `user_permissions` (`UNIQUE (user_id, permission_key)`), `audit_logs` (`json` previous/new values, index `(entity_type, entity_id, created_at DESC)`).
4. CHECKs are added with `DB::statement('ALTER TABLE … ADD CONSTRAINT … CHECK (…)')` after `Schema::create`.

### Step 2 — Enums (`app/Enums/`)

`UserRole`, `AccountType`, `AreaUnitType`, `WardUnitType`, `PermissionTier`, `ActorType`, `PermissionKey` (47 cases). Models cast columns to them.

### Step 3 — Models and support

- `App\Models\User` (`HasUuids`, `$hidden = ['password_hash']`, `getAuthPassword()`), `Customer`, `Permission`, `UserPermission`, `AuditLog` (no `updated_at`; `updating`/`deleting` throw).
- `App\Support\Phone::normalize()` / `isValid()` — accepts `+880…`, `880…`, `01…` with separators; canonical `01[3-9]XXXXXXXX`.
- `App\Support\CustomerAddress` value object.

### Step 4 — Services

- `App\Services\Customers\CustomerService` (`findByPhone`, `createGuestReference`, `upsertByPhone` via `INSERT … ON DUPLICATE KEY UPDATE`, `promoteToRegistered`, `updateAddress`, `list`).
- `App\Services\Staff\UserService`, `App\Services\Auth\PermissionService` (storage only here; resolution is spec 03), `App\Services\Audit\AuditLogger` (`append`, `forEntity` — no update/delete).
- Unique-violation mapping: catch `UniqueConstraintViolationException` (MySQL 1062) and translate by index name to `CUSTOMER_PHONE_EXISTS`, `USER_IDENTIFIER_EXISTS`, `USER_PHONE_EXISTS`, `SYSTEM_ADMIN_EXISTS`.

### Step 5 — Seeders

`PermissionSeeder` (idempotent `upsert` on `key`), `GeographySeeder`.

### Step 6 — Tests (`tests/spec-01-auth/` and `tests/shared/`)

The ten tests in the spec's "Tests required" list, run against MySQL: role CHECK rejects `SUPER_ADMIN`/`STAFF`, one account per phone, concurrent upsert yields one customer (two DB connections), domain separation CHECK, single system admin via the generated column, catalogue = §5.18, `courier.manage` ≠ `courier.select`, discriminators persist, audit append-only, transaction rollback on InnoDB.

---

## Critical files created

`database/migrations/2026_12_01_000100_create_identity_tables.php`, `app/Enums/*`, `app/Models/{User,Customer,Permission,UserPermission,AuditLog}.php`, `app/Support/{Phone,CustomerAddress}.php`, `app/Services/{Customers,Staff,Auth,Audit}/*`, `database/seeders/{PermissionSeeder,GeographySeeder}.php`, tests.

## Out of scope (deferred, per spec)

System-Admin seeder and login (03), permission enforcement (03), customer auth routes (08), orders/catalogue/coupons/CMS (later specs), `customer_risk_checks` (16).

## Verification

```bash
php artisan migrate && php artisan db:seed --class=PermissionSeeder
php artisan db:seed --class=PermissionSeeder     # second run changes nothing
php artisan test --testsuite=spec01 && php artisan test --testsuite=shared
```

`Permission::count()` is 47; a raw `INSERT … role = 'SUPER_ADMIN'` fails with MySQL error 3819.
