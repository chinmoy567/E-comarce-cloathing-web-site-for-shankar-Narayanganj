<?php

namespace App\Services\Staff;

use App\Enums\ActorType;
use App\Enums\PermissionKey;
use App\Enums\PermissionTier;
use App\Enums\UserRole;
use App\Exceptions\Conflict;
use App\Exceptions\Forbidden;
use App\Exceptions\NotFound;
use App\Exceptions\ValidationFailed;
use App\Models\Permission;
use App\Models\User;
use App\Rules\StrongPassword;
use App\Services\Audit\AuditLogger;
use App\Services\Auth\PermissionService;
use App\Services\Auth\StaffSessions;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\QueryException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

/**
 * Manager account management (spec 03, 06-rbac §5.10 to §5.16).
 *
 * Every rule here is enforced on the server, on top of the route's `can:`
 * middleware, because hiding a button is never a security control (§5.15 rule 9).
 * The change and its audit row share one transaction, so one cannot exist
 * without the other (§5.15 rule 10).
 *
 * There is deliberately no way to set or change a role: the only role this
 * service can create is MANAGER, and every target is looked up with role =
 * MANAGER. That makes the seeded system Admin untouchable here, even by the
 * Admin itself (§5.12.3), and removes any "change role" path (§5.15 rule 7).
 */
final class ManagerService
{
    public function __construct(
        private readonly UserService $users,
        private readonly PermissionService $permissions,
        private readonly AuditLogger $audit,
        private readonly StaffSessions $sessions,
    ) {}

    public function paginate(int $perPage = 20, int $page = 1): LengthAwarePaginator
    {
        return $this->users->listManagers($perPage, $page);
    }

    /** @throws NotFound when the id is not a Manager (an Admin or customer id is "not found" here) */
    public function find(string $id): User
    {
        return User::query()->managers()->find($id) ?? throw new NotFound('Manager not found.');
    }

    /**
     * The ASSIGNED-tier permissions an actor could hand out, with whether the
     * actor holds each one (the form disables the ones it does not).
     *
     * @return Collection<int, array{key: string, label: string, administrative: bool, held: bool}>
     */
    public function assignableFor(User $actor): Collection
    {
        $held = $this->permissions->effectiveKeys($actor);

        return Permission::query()
            ->where('manager_tier', PermissionTier::ASSIGNED->value)
            ->get()
            ->sortBy('key', SORT_STRING)
            ->map(fn (Permission $p) => [
                'key' => $p->key,
                'label' => $p->label,
                'administrative' => (bool) $p->is_administrative,
                'held' => in_array($p->key, $held, true),
            ])
            ->values();
    }

    /**
     * @param  list<string>  $permissionKeys  ASSIGNED-tier keys to grant now
     *
     * @throws Forbidden FORBIDDEN | CANNOT_GRANT_UNHELD_PERMISSION
     * @throws ValidationFailed WEAK_PASSWORD | PERMISSION_NOT_ASSIGNABLE | UNKNOWN_PERMISSION
     * @throws Conflict USER_IDENTIFIER_EXISTS
     */
    public function create(User $actor, string $userIdentifier, string $password, array $permissionKeys = []): User
    {
        $this->assertAdmin($actor);
        $this->assertStrong($password);
        $keys = $this->assertAssignable($permissionKeys);
        $this->assertActorHolds($actor, $keys);

        return DB::transaction(function () use ($actor, $userIdentifier, $password, $keys) {
            $manager = $this->users->create(UserRole::MANAGER, Hash::make($password), [
                'user_identifier' => $userIdentifier,
                // The Admin chose this password, so the Manager must replace it at first login (spec 03 Q6).
                'must_change_password' => true,
                'created_by' => $actor->id,
            ]);

            $this->record($actor, $manager, 'manager_created', null, [
                'user_identifier' => $manager->user_identifier,
                'role' => UserRole::MANAGER->value,
            ]);

            foreach ($keys as $key) {
                $this->permissions->grant($manager->id, $key, $actor->id);
                $this->record($actor, $manager, 'permission_grant', ['permission' => null], ['permission' => $key]);
            }

            return $manager;
        });
    }

    /**
     * @param  array{user_identifier?: string, password?: string}  $changes
     *
     * @throws NotFound|Forbidden|ValidationFailed|Conflict
     */
    public function update(User $actor, string $id, array $changes): User
    {
        if (isset($changes['password'])) {
            $this->assertStrong($changes['password']);
        }

        return DB::transaction(function () use ($actor, $id, $changes) {
            $manager = $this->lockTarget($actor, $id);

            $before = [];
            $after = [];
            $fields = [];

            if (isset($changes['user_identifier']) && $changes['user_identifier'] !== $manager->user_identifier) {
                $before['user_identifier'] = $manager->user_identifier;
                $after['user_identifier'] = $changes['user_identifier'];
                $fields['user_identifier'] = $changes['user_identifier'];
            }

            $passwordChanged = isset($changes['password']);
            if ($passwordChanged) {
                $fields['password_hash'] = Hash::make($changes['password']);
                // A password set by the Admin is a temporary one.
                $fields['must_change_password'] = true;
                $after['password_changed'] = true; // the value itself is never recorded
            }

            if ($fields !== []) {
                $manager = $this->users->update($manager->id, $fields);
                $this->record($actor, $manager, 'manager_updated', $before ?: null, $after);
            }

            if ($passwordChanged) {
                $this->sessions->revokeAll($manager->id);
            }

            return $manager;
        });
    }

    public function deactivate(User $actor, string $id): User
    {
        return $this->setActive($actor, $id, false);
    }

    public function reactivate(User $actor, string $id): User
    {
        return $this->setActive($actor, $id, true);
    }

    /**
     * @throws Conflict MANAGER_HAS_HISTORY when other records still point at the account
     */
    public function delete(User $actor, string $id): void
    {
        try {
            DB::transaction(function () use ($actor, $id) {
                $manager = $this->lockTarget($actor, $id);

                // Identifier and role are copied into the audit row, so the history
                // still says who was deleted after the account is gone.
                $this->record($actor, $manager, 'manager_deleted', [
                    'user_identifier' => $manager->user_identifier,
                    'role' => $manager->role->value,
                ], []);

                $this->sessions->revokeAll($manager->id);
                $manager->delete(); // user_permissions rows go with it (ON DELETE CASCADE)
            });
        } catch (QueryException $e) {
            // SQLSTATE 23000 / error 1451: a row elsewhere still references this account.
            if (($e->errorInfo[1] ?? null) === 1451) {
                throw Conflict::withCode('MANAGER_HAS_HISTORY', 'This Manager has recorded activity and cannot be deleted. Deactivate the account instead.');
            }

            throw $e;
        }
    }

    /**
     * Replace the Manager's ASSIGNED grants with exactly this set (idempotent).
     *
     * @param  list<string>  $permissionKeys
     * @return list<string> the Manager's grants afterwards, sorted
     *
     * @throws Forbidden FORBIDDEN | CANNOT_MODIFY_SELF | CANNOT_GRANT_UNHELD_PERMISSION
     * @throws NotFound|ValidationFailed
     */
    public function setPermissions(User $actor, string $id, array $permissionKeys): array
    {
        if (! $this->permissions->allows($actor, PermissionKey::PERMISSION_ASSIGN)) {
            throw new Forbidden;
        }

        $wanted = $this->assertAssignable($permissionKeys);

        return DB::transaction(function () use ($actor, $id, $wanted) {
            $manager = $this->lockTarget($actor, $id, requireAdmin: false);

            $current = $this->permissions->grantsFor($manager);
            $added = array_values(array_diff($wanted, $current));
            $removed = array_values(array_diff($current, $wanted));

            // Granting and revoking both need the actor to hold the key, checked now, not at use time.
            $this->assertActorHolds($actor, array_merge($added, $removed));

            foreach ($added as $key) {
                $this->permissions->grant($manager->id, $key, $actor->id);
                $this->record($actor, $manager, 'permission_grant', ['permission' => null], ['permission' => $key]);
            }
            foreach ($removed as $key) {
                $this->permissions->revoke($manager->id, $key);
                $this->record($actor, $manager, 'permission_revoke', ['permission' => $key], ['permission' => null]);
            }

            return $this->permissions->grantsFor($manager);
        });
    }

    private function setActive(User $actor, string $id, bool $active): User
    {
        return DB::transaction(function () use ($actor, $id, $active) {
            $manager = $this->lockTarget($actor, $id);
            if ($manager->is_active === $active) {
                return $manager;
            }

            $manager = $this->users->update($manager->id, ['is_active' => $active]);
            $this->record(
                $actor,
                $manager,
                $active ? 'manager_reactivated' : 'manager_deactivated',
                ['is_active' => ! $active],
                ['is_active' => $active],
            );

            if (! $active) {
                $this->sessions->revokeAll($manager->id); // access ends now, not at expiry
            }

            return $manager;
        });
    }

    /**
     * Load the target for update. Only MANAGER rows are visible, so the system
     * Admin (an ADMIN row) is a 404 here. Self-targeting is refused (§5.15 rule 4).
     */
    private function lockTarget(User $actor, string $id, bool $requireAdmin = true): User
    {
        $manager = User::query()->managers()->lockForUpdate()->find($id)
            ?? throw new NotFound('Manager not found.');

        if ($manager->id === $actor->id) {
            throw Forbidden::withCode('CANNOT_MODIFY_SELF', 'You cannot change your own account or permissions.');
        }
        if ($requireAdmin) {
            $this->assertAdmin($actor);
        }

        return $manager;
    }

    /** Manager accounts are managed by the Admin only (§5.14 Rule 2). */
    private function assertAdmin(User $actor): void
    {
        if ($actor->role !== UserRole::ADMIN || $actor->is_active === false) {
            throw new Forbidden;
        }
    }

    private function assertStrong(string $password): void
    {
        if (! StrongPassword::passes($password)) {
            throw ValidationFailed::withCode('WEAK_PASSWORD', StrongPassword::message(), [
                ['field' => 'password', 'message' => StrongPassword::message()],
            ]);
        }
    }

    /**
     * Every key must exist and be ASSIGNED for Managers. A YES key is already
     * theirs by role; a NO key is Admin-only and must never reach a Manager (§5.13).
     *
     * @param  list<string>  $keys
     * @return list<string> unique, sorted
     */
    private function assertAssignable(array $keys): array
    {
        $keys = array_values(array_unique($keys));
        sort($keys, SORT_STRING);

        $tiers = Permission::query()->whereIn('key', $keys)->pluck('manager_tier', 'key');

        foreach ($keys as $key) {
            if (! $tiers->has($key)) {
                throw ValidationFailed::withCode('UNKNOWN_PERMISSION', 'This permission does not exist.', [
                    ['field' => 'permissions', 'message' => "Unknown permission: {$key}."],
                ]);
            }
            $tier = $tiers[$key] instanceof PermissionTier ? $tiers[$key]->value : $tiers[$key];
            if ($tier !== PermissionTier::ASSIGNED->value) {
                throw ValidationFailed::withCode('PERMISSION_NOT_ASSIGNABLE', 'This permission cannot be assigned to a Manager.', [
                    ['field' => 'permissions', 'message' => "{$key} cannot be assigned."],
                ]);
            }
        }

        return $keys;
    }

    /** §5.15 rule 6: nobody hands out what they do not hold. */
    private function assertActorHolds(User $actor, array $keys): void
    {
        foreach ($keys as $key) {
            if (! $this->permissions->allows($actor, $key)) {
                throw Forbidden::withCode('CANNOT_GRANT_UNHELD_PERMISSION', 'You cannot grant or revoke a permission you do not hold.');
            }
        }
    }

    private function record(User $actor, User $target, string $action, ?array $previous, ?array $new): void
    {
        $this->audit->append([
            'entity_type' => 'user',
            'entity_id' => $target->id,
            'action' => $action,
            'previous_value' => $previous,
            // The actor's identifier is copied in, so the trail still names them if the account is deleted later.
            'new_value' => $new === null ? null : $new + ['actor' => $actor->user_identifier],
            'actor_user_id' => $actor->id,
            'actor_type' => ActorType::USER,
        ]);
    }
}
