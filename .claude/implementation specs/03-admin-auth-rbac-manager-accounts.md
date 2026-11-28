# 03 — Admin Seed, Back-office Authentication, RBAC Middleware, Manager Account Management

## Goal

After this slice the back-office is reachable and correctly gated: an idempotent seeder creates the single protected system Admin from environment variables; Admin/Manager users log in through the `admin` session guard, which can never be used on customer routes; every protected route can declare a required permission key that is enforced server-side against the §5.18 matrix plus per-user grants; and the Admin can create, update, deactivate, delete Managers and grant/revoke their `Assigned` permissions under the full hierarchy rules — with every permission-changing action audited. Every later admin feature simply adds `can:<permission.key>` middleware (or `$this->authorize()` / `Gate::authorize()`) instead of re-deriving authorization.

## Requirement references

- `02-customer.md` §2.7 — initial administrator account created via database seed at first deployment; bootstrap credentials from env vars; password changed on first login; no back-office UI for creating it.
- `02-customer.md` §2.8 — Admin creates Manager accounts with User ID + Password; each Manager account separate from the Admin account.
- `02-customer.md` §2.4 — sessions are server-side Laravel sessions behind an httpOnly, secure, encrypted cookie with a defined expiry and renewal; **customer and admin/manager sessions use separate authentication guards** so neither can access the other's routes.
- `06-rbac.md` §5.10–5.11 — Admin → Manager hierarchy; no Super Admin, no Staff; Manager must not manage Admin accounts, other Manager accounts, its own role, or its own permissions.
- `06-rbac.md` §5.12 — what Admin can and cannot do; Admin cannot create another Admin through the back-office UI; Admin cannot grant a permission it does not itself possess.
- `06-rbac.md` §5.12.1 — seed reads `SEED_ADMIN_USER_ID` / `SEED_ADMIN_PASSWORD` from env, validates presence, hashes the password, creates role `ADMIN`, never stores/logs/exposes/commits the plaintext.
- `06-rbac.md` §5.12.2 — the seed is idempotent and must not create a duplicate Admin; use unique constraints and/or upsert.
- `06-rbac.md` §5.12.3 — the seeded Admin carries `is_system_admin` and is protected from deletion, role change, disabling, and permission change — including by the Admin itself through the normal account-management UI.
- `06-rbac.md` §5.13 — what Managers may and must not do.
- `06-rbac.md` §5.14 Rule 2 — Manage Admin: No/No; Create/Update/Delete/Deactivate Manager: Admin Yes, Manager No.
- `06-rbac.md` §5.15 rules 1–10 — permission assignment rules, including rule 6 (grantor cannot grant what it does not hold, enforced **at grant time**), rule 7 (no role set above the actor's own management scope, at creation *or* later change), rule 9 (backend authorizes every permission-changing action), rule 10 (every such action is audit-logged).
- `06-rbac.md` §5.16 — permission-key ↔ matrix-row mapping; `permission.assign` gates granting/revoking `Assigned`-tier permissions; `courier.manage` and `courier.select` are separate checks.
- `06-rbac.md` §5.17 — operational vs administrative permission separation.
- `06-rbac.md` §5.18 — the permission matrix the backend must enforce for every protected endpoint.
- `06-rbac.md` §5.19 — role enum; customer role never grants back-office access.
- `11-security-hardening.md` §11.3 — Admin/Manager login rate-limited by the same mechanism as customer login, "no exemption for back-office accounts"; general per-account ceiling on authenticated routes.
- `11-security-hardening.md` §11.7 — password hashing, minimum password policy, bounded and revocable sessions, RBAC re-checked server-side on every request.
- `11-security-hardening.md` §11.5 — cookie flags (`httpOnly`, `secure`, `sameSite`), CSRF protection for cookie sessions (Laravel `VerifyCsrfToken`).
- Skills: `backend` §4, `security` §2 (full RBAC list), `test` §2 (required RBAC coverage), `database` §2.2.

## Depends on

- **01** — Laravel app, exception taxonomy, Form Request convention, pagination, logging, config.
- **02** — `users`, `customers`, `permissions` (seeded), `user_permissions`, `audit_logs`; `UserRole` enum; `Hash`; `DB::transaction()`; `PermissionKey` enum.

## Scope

**In scope**

- `SystemAdminSeeder` creating the system Admin, idempotently.
- The `admin` session guard (`config/auth.php`), login, logout, session renewal and revocation.
- `auth:admin` middleware, the `RequirePasswordChanged` and `EnsureActiveStaff` middleware, and permission gates usable as `can:<key>`.
- The permission-resolution service (role tier + per-user grants → effective permissions) behind `Gate::before` / `Gate::define`.
- Admin/Manager login, logout, "who am I" (shared to every admin view), and forced first-login password change.
- Manager account management: list, create, update, deactivate/reactivate, delete.
- Manager permission grant/revoke.
- Audit-log write on every account and permission change; audit-log read endpoint.
- Admin back-office Blade views: login page, forced password-change page, Managers list/detail with permission checkboxes, and the admin layout with permission-aware navigation (`@can`).

**Out of scope / deferred**

- Customer registration/login/profile/password recovery — deferred to spec **08** (customer sessions use the separate `customer` guard; this slice only guarantees the guards cannot cross).
- Rate limiting implementation — deferred to spec **04**; this slice declares which endpoints need which limits, and spec 04 wires them.
- Every domain feature that *uses* the permission gates — deferred to its own spec.
- Admin/Manager password **self-service** recovery (an in-app "forgot password" flow for back-office accounts) — no PRD defines one, and §2.5's flow is explicitly customer-and-email-only. The operational recovery path for the seeded Admin is the Artisan command under "Backend work"; a Manager who forgets their password is reset by the Admin via the existing Manager-update route.

## Database changes

No new migration is needed for sessions: Laravel's `sessions` table (spec 01, database session driver) stores every session server-side, with `user_id`, `ip_address`, `user_agent` and `last_activity`, so any session can be revoked by deleting its row (§11.7). The original `refresh_tokens` table is **not** carried over (spec 23 §5.2).

No other schema change: `users`, `permissions`, `user_permissions`, and `audit_logs` already exist from spec 02.

## Backend work

### Seeder

`database/seeders/SystemAdminSeeder.php`, run via `php artisan db:seed --class=SystemAdminSeeder --force` (over SSH on the host).

Sequence, exactly per §5.12.1:

1. Read `SEED_ADMIN_USER_ID` and `SEED_ADMIN_PASSWORD` (through `config('frabrilike.seed_admin.*')`). If either is missing or empty, exit non-zero with `"SEED_ADMIN_USER_ID and SEED_ADMIN_PASSWORD must both be set"` — naming the variables, never printing a value.
2. Validate the password against the minimum policy (§11.7) and fail the run if it does not meet it.
3. Hash with `Hash::make()` (spec 02).
4. `DB::table('users')->insertOrIgnore([...role ADMIN, user_identifier, password_hash, is_system_admin => 1, must_change_password => 1])` — MySQL `INSERT IGNORE` against spec 02's unique `system_admin_flag` generated column, so concurrent or repeated runs cannot produce a second Admin (§5.12.2). The returned affected-row count tells the seeder which message to print.
5. Log only `"System admin already exists; no changes made."` or `"System admin created."` — never the identifier's password, never the hash.
6. Append an `audit_logs` row with `actor_type = 'SYSTEM'`, `action = 'admin_seeded'`.

`must_change_password = true` implements §2.7's note. The plaintext appears in no database column, no log line, and no tracked file (§5.12.1 items 6–9).

### Out-of-band Admin password reset

`app/Console/Commands/ResetAdminPassword.php`, run via `php artisan admin:reset-password` over SSH.

No PRD defines a recovery path for the seeded Admin, and §5.12.3 makes that account non-deletable — leaving the platform one forgotten password away from being unadministrable. This Artisan command closes that hole without widening the attack surface. It is **deliberately not an HTTP endpoint**: a network-reachable admin reset is a much larger risk than the problem it solves, and §5.12's "no UI path to create an Admin" reflects the same reasoning.

1. It is reachable only from the server shell (Artisan commands are never routed over HTTP), so the operator must already hold SSH access to the hosting account and therefore the `.env` database credentials; the command grants no privilege they lack.
2. Read the new password with `$this->secret()` (hidden prompt) or `ADMIN_RESET_PASSWORD`; validate against the §11.7 policy; never echo or log it.
3. `User::where('is_system_admin', true)->update(['password_hash' => Hash::make($pw), 'must_change_password' => true])` — scoped by the flag, so it can never touch a Manager, create an account, or change a role (§5.12).
4. Delete every `sessions` row for that user (`DB::table('sessions')->where('user_id', $id)->delete()`) — recovery assumes the previous credential may be compromised.
5. Append an `audit_logs` row: `actor_type = 'SYSTEM'`, `actor_user_id = NULL`, `action = 'OUT_OF_BAND_ADMIN_RESET'`, so the event is permanently distinguishable from an in-app password change (§5.15 rule 10).
6. Print only `"System admin password reset; the account must change it at next login."`

Adds no permission key, role, endpoint, or UI — §5.16 and §5.12 are untouched.

### Session design

- **Guard:** `config/auth.php` defines the `admin` guard (`driver: session`) with an `admin_users` provider: an Eloquent provider on `User` whose query is limited to `role IN ('ADMIN','MANAGER')` and whose credential field is `user_identifier`. The `customer` guard (spec 08) uses a separate provider limited to `role = 'CUSTOMER'`.
- **Session storage:** database session driver; cookie `frabrilike_session`, `http_only`, `secure` (production), `same_site=strict` for the back-office (§2.4, §11.5). Idle lifetime 120 minutes and an absolute lifetime of 7 days (`SESSION_LIFETIME`, plus a login timestamp checked by middleware), both configurable.
- **Login:** `Auth::guard('admin')->attempt(...)`; on success `session()->regenerate()` (session-fixation defence), `last_login_at` updated, audit row written.
- **CSRF:** Laravel's `VerifyCsrfToken` checks the token on every state-changing request (`@csrf` in forms, `X-CSRF-TOKEN` header from Alpine.js). A mismatch returns 419, logged as `csrf_failure` in `audit_logs`. The old double-submit cookie is gone.
- **Guard separation (§2.4):** routes in `routes/admin.php` use `auth:admin`. A browser signed in only as a customer has no `admin` guard user, so it is redirected to `/admin/login`, and vice versa. Even though both guards share one session cookie, each guard stores its own login key, and the providers exclude each other's roles.
- **Revocation:** logout calls `Auth::guard('admin')->logout()`, `session()->invalidate()` and `regenerateToken()`. Deactivating a Manager, deleting one, or changing a password deletes that user's other `sessions` rows, so access ends at once rather than at expiry (§11.7).

### Middleware and gates

```php
Route::middleware(['auth:admin', EnsureActiveStaff::class, RequirePasswordChanged::class])
```
`auth:admin` loads the user from the session (unauthenticated → redirect to `/admin/login`, or 401 `UNAUTHORIZED` for JSON). `EnsureActiveStaff` logs out and rejects with 401 if `is_active = false`. `RequirePasswordChanged` redirects to `/admin/change-password` (403 `PASSWORD_CHANGE_REQUIRED` for JSON) while `must_change_password` is true.

```php
->middleware('can:order.confirm')     // or $this->authorize('order.confirm') in a controller
```
`AuthServiceProvider`/`AppServiceProvider` registers one gate per row of `permissions` (`Gate::define($key, fn (User $u) => app(PermissionService::class)->allows($u, $key))`). A missing permission is 403 `FORBIDDEN`. Per §11.7 this is re-evaluated **on every request** — grants are loaded once per request at most (memoized on the request), never cached across requests in a way that survives a revoke.

**Effective-permission resolution** (`app/Services/Auth/PermissionService.php`):

```text
if user.role === 'ADMIN'            → every permission whose admin_tier = 'YES'
if user.role === 'MANAGER'          → { p : p.manager_tier = 'YES' } ∪ { p : p.manager_tier = 'ASSIGNED' AND granted to this user }
                                      (p.manager_tier = 'NO' is never included, even if a grant row somehow exists)
```

A `manager_tier = 'NO'` permission is unreachable for a Manager by construction — the grant endpoint refuses to create such a row (below), and resolution filters it out regardless, so a stray row cannot escalate.

### Routes

All in `routes/admin.php` (prefix `/admin`, `web` middleware group, so sessions and CSRF apply). Every one requires `auth:admin` except the login routes. Forms post with method spoofing (`@method('PATCH')`) where needed.

| Method | Path | Auth | Permission |
| --- | --- | --- | --- |
| `GET` | `/admin/login` | guest | none |
| `POST` | `/admin/login` | guest | none |
| `POST` | `/admin/logout` | admin | none |
| `GET` | `/admin/me` (JSON, for Alpine components; the same data is shared to every admin view) | admin | none |
| `GET`/`POST` | `/admin/change-password` | admin | none (self only) |
| `GET` | `/admin/permissions` (JSON catalogue) | admin | none (catalogue is not sensitive) |
| `GET` | `/admin/managers` | admin | `user.manager.create`¹ |
| `GET` | `/admin/managers/create` | admin | `user.manager.create` |
| `POST` | `/admin/managers` | admin | `user.manager.create` |
| `GET` | `/admin/managers/{id}` | admin | `user.manager.update` |
| `PATCH` | `/admin/managers/{id}` | admin | `user.manager.update` |
| `POST` | `/admin/managers/{id}/deactivate` | admin | `user.manager.update` |
| `POST` | `/admin/managers/{id}/reactivate` | admin | `user.manager.update` |
| `DELETE` | `/admin/managers/{id}` | admin | `user.manager.delete` |
| `PUT` | `/admin/managers/{id}/permissions` | admin | `permission.assign` |
| `GET` | `/admin/audit-logs` | admin | `audit.view` |

Errors on Blade routes follow spec 01: validation errors redirect back with field errors, 403 renders the forbidden page, 401 redirects to `/admin/login`. The error `code`s below are kept as the flashed error key and in JSON responses, so tests can assert them.

¹ §5.18 has no separate "Manager View" row; listing Managers is part of Manager management, which is `No` for Manager. Gating the list on `user.manager.create` keeps the list Admin-only without inventing a new permission key (§5.16 forbids inventing keys).

### Form Requests and view data

```text
AdminLoginRequest            user_identifier: required|string, password: required|string
  → on success: redirect to /admin (or /admin/change-password when must_change_password)
  → view data shared to every admin view (View::composer): 
      currentStaff = { id, userIdentifier, role: ADMIN|MANAGER, isSystemAdmin, permissions: string[] }
  (no token exists; the session cookie is the only credential and is never in a body)

ChangePasswordRequest        current_password: required|current_password:admin, new_password: required|confirmed|StrongPassword

CreateManagerRequest         user_identifier, password (StrongPassword), permissions[]: array of ASSIGNED-tier keys
  → Manager view model: { id, userIdentifier, role: MANAGER, isActive, permissions: string[], createdAt }

UpdateManagerRequest         user_identifier?, password?
  (`role` is deliberately absent — see "No separate change-role action" below; the
   BaseFormRequest unknown-field rule rejects it)

SetManagerPermissionsRequest permissions: present|array, permissions.*: string
  → { permissions: string[] }
```

### Validation rules

- `userIdentifier`: 3–64 chars, `^[a-zA-Z0-9._-]+$`, trimmed, compared case-insensitively for uniqueness.
- `password`: minimum policy (§11.7) — ≥ 12 characters, at least one letter and one digit. The same policy applies to the seeder, to Manager creation, and to password change; it is one shared rule object (`App\Rules\StrongPassword`).
- `permissions[]`: every element must exist in the `permissions` catalogue and have `manager_tier = 'ASSIGNED'`. A `YES`-tier key is rejected as `ValidationFailed` `PERMISSION_NOT_ASSIGNABLE` (it is already held by role). A `NO`-tier key is rejected the same way — this is the schema-level expression of §5.13's "Managers must NOT be able to… manage RBAC configuration."

### Service-layer rules and transaction boundaries

**`ManagerService::create`** — inside `DB::transaction()`:
1. Assert `$actor->role === UserRole::ADMIN` (§5.14 Rule 2: Manager cannot create a Manager). A Manager reaching here is already blocked by `can:user.manager.create` since that row is `No` for Manager, but the service asserts it again — defence in depth per §5.15 rule 9.
2. Assert the target role is `MANAGER`. **There is no request field for role**, so creating an Admin through this endpoint is structurally impossible (§5.12 "Admin cannot create another Admin account through the normal back-office UI", §5.12.3).
3. Enforce §5.15 rule 6 for every requested permission: the actor must currently hold it. Rejection is `Forbidden` `CANNOT_GRANT_UNHELD_PERMISSION`, raised **at create time**, not deferred to use.
4. Insert the user, insert the grants, append one `audit_logs` row for the account creation and one per permission granted.

**`ManagerService::update`** — inside `DB::transaction()`:
1. Load the target (`User::where('role', 'MANAGER')->lockForUpdate()->findOrFail($id)`); reject with `NotFound` if not a `MANAGER` row. This single check makes every §5.12.3 protection hold on this endpoint: the system Admin is an `ADMIN` row and therefore cannot be updated, disabled, or role-changed here.
2. Reject `$id === $actor->id` with `Forbidden` `CANNOT_MODIFY_SELF` (§5.11 "Modify their own role or their own permissions"; §5.15 rule 4).
3. Apply changes; append an audit row with `previous_value`/`new_value` for each changed field. A password change records that the password changed, never the value.

**No separate change-role action (§5.15 rule 7).** There is no endpoint, and no request field anywhere in this slice, that sets or changes `users.role`. A role is fixed at creation and the only creatable role is `MANAGER`. This satisfies rule 7's "This applies both when creating a new account and when changing an existing account's role… There is no separate 'change role' action that bypasses this scope check" by removing the action entirely rather than guarding it.

**`ManagerService::delete`** — inside `DB::transaction()`: reject unless the target is a `MANAGER`; reject self-deletion; delete (cascading `user_permissions`); append an audit row capturing the deleted account's identifier and role in `previous_value`.

**`ManagerService::setPermissions`** — inside `DB::transaction()`, the enforcement point for §5.16's description of `permission.assign`:
1. `can:permission.assign` has already run.
2. Reject `$id === $actor->id` (§5.15 rule 4 — no self-grant).
3. Reject unless the target is a `MANAGER` (§5.11, §5.12.3 — a Manager's permissions cannot be changed by a Manager, and an Admin's cannot be changed here at all).
4. For every key in the requested set **and** every key being revoked, assert `actor` currently holds it (§5.15 rule 6, enforced at grant time).
5. Assert every key has `manager_tier = 'ASSIGNED'`.
6. Diff against current grants; insert additions, delete removals; append one `audit_logs` row per grant and per revoke with `action = 'permission_grant'` / `'permission_revoke'`, `previous_value`, `new_value`, and `actor_user_id` (§5.15 rule 10).

### Error cases

| Case | Status | `code` |
| --- | --- | --- |
| Bad credentials, or account inactive | 401 | `INVALID_CREDENTIALS` (identical message either way — never reveals whether the identifier exists) |
| No admin session (missing, expired, or a customer-only session) | 401 / redirect to `/admin/login` | `UNAUTHORIZED` |
| CSRF token missing or mismatched | 419 | `CSRF_FAILED` |
| Authenticated but lacking the permission | 403 | `FORBIDDEN` |
| Target is not a Manager (Admin or customer row) | 404 | `NOT_FOUND` |
| Acting on own account where forbidden | 403 | `CANNOT_MODIFY_SELF` |
| Granting a permission the actor lacks | 403 | `CANNOT_GRANT_UNHELD_PERMISSION` |
| Granting a `YES`/`NO`-tier key | 400 | `PERMISSION_NOT_ASSIGNABLE` |
| Duplicate `userIdentifier` | 409 | `USER_IDENTIFIER_EXISTS` |
| Password below policy | 400 | `WEAK_PASSWORD` |
| `mustChangePassword` still true on a non-exempt route | 403 | `PASSWORD_CHANGE_REQUIRED` |

## Frontend work

Admin back-office Blade views under `resources/views/admin/`, extending `layouts/admin.blade.php`. None of these are indexed (`seo` skill: the back-office has no SEO requirements; every admin view sends `noindex` and `robots.txt` in spec 07 disallows `/admin`).

- **`/admin/login`** (`admin/auth/login.blade.php`) — User ID + password form posting to `/admin/login` with `@csrf`. States: idle, submitting (button disabled via Alpine.js `x-data`), error (single generic "Invalid user ID or password", from the flashed error), success → redirect. Inputs 44px, labels above fields, `#DC143C` focus border (`design` skill: Form Inputs).
- **`/admin/change-password`** — shown when `mustChangePassword` is true; the app shell redirects here from every other admin route until it is false (§2.7).
- **Admin layout** — header with a logout form; navigation items wrapped in `@can('cms.manage')` etc., so a Manager without `cms.manage` never sees the CMS entry. Per the `frontend` skill §3, this is UX clarity only — every action's real gate is the route's `can:` middleware, and the 403 page renders gracefully when it fires.
- **`/admin/managers`** — paginated list: User ID, status badge, created date. Mobile: one card per row, 80px tall, tap to open. `Add Manager` button 44px.
- **`/admin/managers/create`** and **`/admin/managers/{id}`** — form plus a permission checklist showing only `ASSIGNED`-tier permissions grouped by §5.17's operational/administrative split. A permission the current Admin does not hold is rendered disabled with the reason, matching the backend's rule 6 rejection instead of letting the user discover it on submit.
- **`/admin/audit-logs`** — paginated list of audit entries (entity, action, actor, timestamp), filterable by entity type.
- All pages implement explicit empty / error / success states (and loading states for Alpine.js calls) (`frontend` skill §10). Colours limited to the documented palette; no gradients or shadows beyond the card's `0 1px 2px` (`design` skill).

## Security requirements

- **Authorization is server-side only.** Every route above performs its own `auth:admin` + `can:` check on every request, and services re-assert the critical rules (`01-overview.md` §1.1, `security` skill §0). Frontend navigation hiding is never the control (§5.15, §5.17).
- **Guard isolation (§2.4).** `auth:admin` only accepts a user authenticated through the `admin` guard, whose provider excludes `CUSTOMER` rows. A customer session is structurally useless on back-office routes.
- **System Admin protection (§5.12.3).** Every Manager-management route filters its target to `role = 'MANAGER'`, so there is no path — including generic account-management endpoints — by which the `is_system_admin` account can be deleted, disabled, role-changed, or have its permissions altered, by a Manager *or* by the Admin itself. `is_system_admin` is never an updatable field in any request type.
- **No self-escalation (§5.15 rules 4, 7).** Self-targeting is rejected on update, delete, and permission-set; no endpoint accepts a `role` field; the only creatable role is `MANAGER`.
- **Grantor ceiling (§5.15 rule 6).** Enforced at grant time inside the transaction, not checked later at use time.
- **Audit (§5.15 rule 10).** Every create, update, deactivate, delete, grant, and revoke appends an `audit_logs` row inside the same transaction as the change, so an audited action and its record cannot diverge.
- **Rate limiting (§11.3).** `POST /admin/login` is declared as requiring the same per-account + per-IP limiter as customer login, explicitly with no back-office exemption; authenticated admin routes get the per-account ceiling. Spec 04 wires these (`throttle:admin-login`, `throttle:auth-ceiling`); until then the routes are marked with the limiter names they expect.
- **Secrets.** `APP_KEY` (session/cookie encryption) and `SEED_ADMIN_*` come from `.env` only. No response body or view ever contains a password hash or a secret. The log redaction processor removes cookie headers and any field named `password`.
- **Credential-enumeration hygiene.** Login returns one message for unknown identifier, wrong password, and inactive account (§11.2's "must not leak whether the underlying identifier exists").
- **Input validation.** Every write route uses a Form Request extending spec 01's `BaseFormRequest`, which rejects unknown fields (§11.6).

## Data integrity / idempotency

- **Idempotent seed (§5.12.2).** `INSERT IGNORE` against spec 02's unique `system_admin_flag` generated column guarantees exactly one Admin regardless of how many times, or how concurrently, the seeder runs.
- **Idempotent grants.** `UNIQUE (user_id, permission_key)` makes re-granting a held permission a no-op; `PUT .../permissions` is a full-set replace, so repeating the same request converges to the same state rather than accumulating rows.
- **Session fixation and revocation.** The session ID is regenerated at login, so a pre-login session ID can never become authenticated, and revocation deletes `sessions` rows so a stolen cookie stops working immediately.
- **Atomic audit.** The change and its `audit_logs` row share one transaction, so an action can never be applied without its audit record.

## Acceptance criteria

1. With `SEED_ADMIN_USER_ID` and `SEED_ADMIN_PASSWORD` set, `php artisan db:seed --class=SystemAdminSeeder` creates one `ADMIN` row with `is_system_admin = true` and `must_change_password = true`.
2. Running the seed a second time prints "already exists", exits 0, and `SELECT count(*) FROM users WHERE role='ADMIN'` is still 1.
3. Running the seed with `SEED_ADMIN_PASSWORD` unset exits non-zero with a message naming the variable, and no value is printed.
4. `grep -r "$SEED_ADMIN_PASSWORD" <application logs>` finds nothing after a successful seed.
5. `POST /admin/login` with the seeded credentials redirects to `/admin/change-password`, sets only the `httpOnly` session cookie, regenerates the session ID, and puts no credential in the body.
6. While `must_change_password` is true, `GET /admin/managers` redirects to `/admin/change-password` (403 `PASSWORD_CHANGE_REQUIRED` for JSON); after `POST /admin/change-password` it returns 200.
7. `POST /admin/login` with a valid identifier and wrong password, and with an unknown identifier, produce identical responses (same redirect, same flashed message).
8. A browser session authenticated only through the `customer` guard (spec 08) is redirected to `/admin/login` (401 for JSON) on every `/admin/*` route.
9. A Manager account posting to `/admin/managers` gets 403, even though the request is otherwise well-formed.
10. `POST /admin/managers` with `user_identifier=m1`, a valid password and `permissions[]=cms.manage` as Admin succeeds; the Manager detail lists `cms.manage`; `GET /admin/me` as that Manager includes `cms.manage` plus every `YES`-tier key and no `NO`-tier key.
11. `PUT /admin/managers/{id}/permissions` with `order.confirm` returns 400 `PERMISSION_NOT_ASSIGNABLE` (it is a `YES`-tier row).
12. `PUT /admin/managers/{id}/permissions` with `rbac.configure` returns 400 `PERMISSION_NOT_ASSIGNABLE` (it is a `NO`-tier row).
13. An Admin whose own grants somehow lack a permission attempting to grant it returns 403 `CANNOT_GRANT_UNHELD_PERMISSION`, and no `user_permissions` row is created.
14. `DELETE /admin/managers/<system-admin-id>` returns 404, and the Admin row is unchanged. The same holds for `PATCH`, `/deactivate`, and `/permissions` against that id.
15. `PATCH /admin/managers/<own-id>` returns 403 `CANNOT_MODIFY_SELF`.
16. No Form Request anywhere in this slice accepts a `role` field — verified by a test that submits one and expects `VALIDATION_ERROR`.
17. After any successful create/update/delete/grant/revoke, `GET /admin/audit-logs` shows a matching row with actor, action, previous and new values, and timestamp.
18. A state-changing admin request without a CSRF token returns 419.
19. After logout, or after the Manager is deactivated, replaying the old session cookie is treated as unauthenticated.
20. At 375px, `/admin/login` and `/admin/managers` render with no horizontal scroll and 44px-minimum touch targets.

## Tests required

Per the `test` skill §2 — Pest feature tests through the real Laravel HTTP kernel (middleware, gates) and a real MySQL test database with seeded Admin/Manager fixtures. Folder `tests/spec-02-admin-rbac/`. The permission-check layer is never mocked, because it is the thing under test.

1. **Every row of the §5.18 matrix** — for each of the 47 permissions: Admin is allowed; a Manager is allowed for `YES`, rejected for `NO`, and for `ASSIGNED` is rejected while ungranted and allowed once granted. One test per row, so a failure names the exact permission.
2. **Manager cannot manage Admin** (§5.11) — as a Manager, attempt to delete, update, deactivate, and change permissions of the Admin account; all rejected.
3. **Manager cannot manage another Manager** (§5.11, §5.14 Rule 2) — create/update/delete/permission-set against a second Manager, all rejected.
4. **Self-escalation ban** (§5.15 rules 4, 7) — a Manager granting itself a permission; any actor attempting to set a role above its scope, at creation and at update. Since no `role` field exists, the test asserts the Form Request rejects a request carrying one.
5. **Grantor cannot exceed own permissions** (§5.15 rule 6) — the grant *call itself* fails, not merely the later use; assert no `user_permissions` row was written.
6. **Protected system Admin** (§5.12.3) — delete/disable/role-change/permission-change of the `is_system_admin` account rejected through every Manager-management endpoint, including as Admin.
7. **Idempotent Admin seed** (§5.12.2) — run the seeder twice, and twice concurrently (two processes); exactly one Admin, no error on the second run.
8. **`courier.manage` vs `courier.select`** (§5.16) — a default Manager passes a `courier.select`-gated route and fails a `courier.manage`-gated one; granting `courier.manage` flips only the second. Tested independently; neither implies the other.
9. **Audit logging for permission-changing actions** (§5.15 rule 10) — every grant/revoke/create/delete test also asserts the audit row, including actor and previous/new values.
10. **Frontend-hiding is not a security boundary** (§5.15, §5.17) — send `POST /admin/managers`, `PUT .../permissions`, and `DELETE /admin/managers/{id}` directly (`$this->actingAs($manager, 'admin')->post(...)`) as an unauthorized actor with no UI involved; assert rejection.
11. **Guard separation** (§2.4) — `actingAs($customerUser, 'customer')` is rejected on every `/admin/*` route (iterate the route list).
12. **Login does not leak account existence** (§11.2) — identical responses for unknown identifier vs. wrong password.
13. **Session revocation** (§11.7) — after logout, deactivation, and password change, the old session no longer authenticates; the session ID changes at login.
14. **Effective-permission resolution ignores stray `NO`-tier grants** — insert a `user_permissions` row for a `NO`-tier key directly at the data layer and assert resolution still excludes it.

## Open questions / assumptions

1. **Session transport.** §2.4 requires a secure server-side session with a defined expiry and renewal, and §11.5 requires CSRF protection for cookie sessions. *Assumption:* Laravel database sessions behind an httpOnly cookie, with Laravel's CSRF token. Idle 120 min / absolute 7 days are not specified anywhere; they are ordinary defaults and env-configurable, consistent with §2.5's "configurable business parameters, not fixed architecture."
2. **Password policy.** §11.7 requires "a minimum password policy" without defining it. *Assumption:* ≥ 12 characters with at least one letter and one digit, applied identically to seed, Manager creation, and password change. Tune via env without changing the mechanism.
3. **Manager list permission.** §5.18 has no "Manager View" row. *Assumption:* gate `GET /api/admin/managers` on `user.manager.create` (Admin-only) rather than inventing a key, since §5.16 forbids inventing permission keys. **Flagged:** if the client wants a Manager to see the roster read-only, that requires a new matrix row and a PRD edit.
4. **Admin password recovery — RESOLVED as a defined operational procedure.** §2.5's recovery flow is explicitly customer-and-email-only, and §2.8 gives Manager accounts only a User ID and password. No PRD defines what happens when the sole Admin forgets its password, and §5.12.3 makes that account non-deletable — so with no recovery path the platform is one forgotten password away from being unadministrable.

   **Resolution: `php artisan admin:reset-password`, a server-side Artisan procedure** (specified under "Backend work"). It is deliberately *not* an HTTP endpoint — a network-reachable admin reset is a far larger attack surface than the problem it solves, and §5.12's "no UI path to create an Admin" reflects the same instinct. Requirements:

   - Runs only from the server shell (SSH to the cPanel account, which already exposes `.env` and the database credentials), so it grants no privilege an attacker at that level does not already have.
   - Resets the password of the **seeded system Admin only**, identified by `is_system_admin = true` — never a Manager, and it cannot create an account or change a role (§5.12: no Admin creation outside the seed).
   - Applies the same hashing helper and password policy as every other path.
   - Sets `must_change_password = true`, so the operator-chosen password is single-use (§2.7's forced-change rule, reused).
   - **Revokes all existing Admin sessions** — recovery assumes the old credential may be compromised.
   - Writes an `audit_logs` entry with `actor_user_id = NULL` and an explicit `OUT_OF_BAND_ADMIN_RESET` action, so the event is permanently visible in the trail (§5.15 rule 10) and distinguishable from an in-app change.

   This adds no permission key, no role, and no UI, so §5.16 and §5.12 are untouched. **Recommend to the client:** set a recoverable email on the Admin account and keep the seed credentials as carefully as the cPanel login and `.env` — the procedure is the floor, not a substitute for credential hygiene.
5. **Manager deletion vs. audit references.** §5.14 Rule 2 permits Manager deletion, while §5.15 rule 10 requires permanent audit records naming the acting user. *Assumption:* `audit_logs.actor_user_id` is `ON DELETE SET NULL` with the actor's identifier also denormalized into `new_value`/`previous_value` at write time, so history survives the account's deletion. **Flagged as a minor conflict:** hard-deleting an account that appears throughout the audit trail is in tension with the "complete and traceable" standard (§5.21.11); deactivation (`is_active = false`) is the safer default and delete should be used sparingly.
6. **`must_change_password` scope.** §2.7's note applies to the seeded Admin. *Assumption:* apply the same flag to newly created Manager accounts, since §11.7 holds back-office accounts to "the same or stricter" policy as customers. This is an extension of a stated rule to a parallel case, not a new requirement; if unwanted, the flag defaults to `false` on Manager creation with no other change.
