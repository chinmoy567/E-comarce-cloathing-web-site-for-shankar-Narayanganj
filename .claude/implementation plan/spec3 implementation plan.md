# Spec 03 — Admin Seed, Back-office Auth, RBAC Middleware, Manager Management

## Context

Builds the Laravel back-office gate: the idempotent `SystemAdminSeeder`, the `admin` session guard, permission gates (`can:`), `RequirePasswordChanged` / `EnsureActiveStaff` middleware, Manager CRUD and permission grants, the audit-log viewer, and the `admin:reset-password` Artisan command.

Spec: `.claude/implementation specs/03-admin-auth-rbac-manager-accounts.md`. Reference implementation: `backend/src/services/adminAuth.service.ts`, `managers.service.ts`, `permissions.service.ts`, `middleware/requireAuth.ts`, `requirePermission.ts`, `scripts/seedAdmin.ts`, `scripts/resetAdminPassword.ts`.

### Decisions carried forward

- **Error codes are stable strings** (`INVALID_CREDENTIALS`, `CANNOT_MODIFY_SELF`, `CANNOT_GRANT_UNHELD_PERMISSION`, `PERMISSION_NOT_ASSIGNABLE`, `PASSWORD_CHANGE_REQUIRED`, …). In Laravel each `AppException` carries its `code`, so one exception class can be thrown with different codes.
- **Audit log listing** needs a cross-entity list (not only per-entity): `AuditLogger::list(filters, pageSize)` backs `/admin/audit-logs`.
- **No role field anywhere**; the only creatable role is `MANAGER`.
- **`must_change_password`** applies to the seeded Admin and to new Managers.
- **JWT/refresh tokens are not carried over.** Sessions are Laravel database sessions; everyone signs in again after cut-over (spec 23 §1).

---

## Migration

None new: `sessions` exists from spec 01; `users`, `permissions`, `user_permissions`, `audit_logs` from spec 02.

## Backend — new files

**Config** — `config/auth.php`: guards `admin` (session, provider `admin_users` = `User` limited to `ADMIN`/`MANAGER`, credential `user_identifier`) and `customer` (used by spec 08). `config/frabrilike.php`: `seed_admin.user_id`, `seed_admin.password` (from env), session absolute lifetime.

**Rules** — `App\Rules\StrongPassword` (≥ 12 chars, a letter and a digit), shared by seeder, Manager create and password change.

**Form Requests** — `AdminLoginRequest`, `ChangePasswordRequest`, `CreateManagerRequest`, `UpdateManagerRequest`, `SetManagerPermissionsRequest` (all extend `BaseFormRequest`, so a `role` field is rejected).

**Middleware** — `EnsureActiveStaff`, `RequirePasswordChanged`.

**Gates** — in `AppServiceProvider::boot()`: `Gate::define($key, …)` for every permission key, resolved by `PermissionService::allows()` (ADMIN → `admin_tier = YES`; MANAGER → `YES` ∪ granted `ASSIGNED`; `NO` never). Memoized per request only.

**Services** — `App\Services\Auth\AdminAuthService` (attempt, regenerate session, `last_login_at`, audit, generic failure), `App\Services\Staff\ManagerService` (`create`, `update`, `deactivate`, `reactivate`, `delete`, `setPermissions`) — every write in `DB::transaction()` with its audit rows; deactivation/deletion/password change delete the user's `sessions` rows.

**Controllers + routes** — `routes/admin.php` (prefix `/admin`, `web` group): login/logout, `me`, change-password, managers, permissions catalogue, audit logs — the table in the spec.

**Seeder / command** — `database/seeders/SystemAdminSeeder.php` (`insertOrIgnore` on the `system_admin_flag` unique), `app/Console/Commands/ResetAdminPassword.php` (`admin:reset-password`, hidden prompt, scoped to `is_system_admin`, deletes that user's sessions, `OUT_OF_BAND_ADMIN_RESET` audit row).

## Frontend — new files

`resources/views/admin/auth/login.blade.php`, `admin/auth/change-password.blade.php`, `admin/managers/{index,create,show}.blade.php` (permission checklist of `ASSIGNED` keys, disabled with reason when the Admin lacks one), `admin/audit-logs/index.blade.php`, navigation in `layouts/admin.blade.php` wrapped in `@can`. A view composer shares `currentStaff` (id, identifier, role, permissions) with every admin view.

## Tests (`tests/spec-02-admin-rbac/`)

The 14 tests in the spec, through the real HTTP kernel: one test per §5.18 row (dataset-driven Pest test), Manager cannot manage Admin or other Managers, self-escalation ban, grantor ceiling, protected system Admin, idempotent seeder (twice and concurrently), `courier.manage` ≠ `courier.select`, audit rows, UI-hiding is not a control, guard separation, non-enumerating login, session revocation, stray `NO`-tier grant ignored.

## Verification

```bash
SEED_ADMIN_USER_ID=… SEED_ADMIN_PASSWORD=… php artisan db:seed --class=SystemAdminSeeder   # twice: one Admin
php artisan test --testsuite=spec02
php artisan admin:reset-password        # on staging only
```

Browser check with the Admin and Manager accounts from `userid_password.md` (never printed): forced password change, Manager list hidden for a Manager, 403 on a direct Manager-create post.
