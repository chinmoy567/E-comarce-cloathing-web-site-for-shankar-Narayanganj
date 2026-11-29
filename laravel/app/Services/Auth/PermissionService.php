<?php

namespace App\Services\Auth;

use App\Enums\PermissionKey;
use App\Enums\PermissionTier;
use App\Enums\UserRole;
use App\Exceptions\ValidationFailed;
use App\Models\Permission;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Permission catalogue reads and ASSIGNED-tier grant storage (spec 02).
 *
 * This layer only stores grants. Who may grant what (tiers, no self-grant,
 * grantor must hold the key) and "may this user do X?" are spec 03, which
 * builds on these methods.
 */
final class PermissionService
{
    /** @return Collection<int, Permission> the whole catalogue in key order */
    public function listAll(): Collection
    {
        // Sorted in PHP so the order is plain byte order, not the column collation's.
        return Permission::query()->get()->sortBy('key', SORT_STRING)->values();
    }

    /**
     * Every key the user may use right now (06-rbac §5.18):
     *  ADMIN    -> every key whose admin_tier is YES
     *  MANAGER  -> manager_tier YES, plus manager_tier ASSIGNED keys granted to them.
     *              A NO key is never included, even if a stray grant row exists.
     *  CUSTOMER -> nothing (a customer never gets back-office access).
     *
     * Read from the database once per request (kept on the request, never in a
     * cache that outlives it), so a revoke applies on the very next request.
     *
     * @return list<string>
     */
    public function effectiveKeys(User $user): array
    {
        $request = app()->bound('request') ? request() : null;
        $slot = 'permissions.'.$user->getKey();
        if ($request !== null && is_array($cached = $request->attributes->get($slot))) {
            return $cached;
        }

        $keys = match ($user->role) {
            UserRole::ADMIN => Permission::query()
                ->where('admin_tier', PermissionTier::YES->value)->pluck('key')->all(),
            UserRole::MANAGER => $this->managerKeys($user),
            default => [],
        };
        sort($keys, SORT_STRING);

        $request?->attributes->set($slot, $keys);

        return $keys;
    }

    /** Drop the per-request memo for a user (called when their grants change). */
    public function forget(string $userId): void
    {
        if (app()->bound('request')) {
            request()->attributes->remove('permissions.'.$userId);
        }
    }

    public function allows(User $user, PermissionKey|string $key): bool
    {
        return in_array($key instanceof PermissionKey ? $key->value : $key, $this->effectiveKeys($user), true);
    }

    /** @return list<string> */
    private function managerKeys(User $user): array
    {
        $granted = $this->grantsFor($user);

        return Permission::query()
            ->where(fn ($q) => $q
                ->where('manager_tier', PermissionTier::YES->value)
                ->orWhere(fn ($q) => $q
                    ->where('manager_tier', PermissionTier::ASSIGNED->value)
                    ->whereIn('key', $granted)))
            ->pluck('key')->all();
    }

    /** @return list<string> the user's granted keys, sorted */
    public function grantsFor(User $user): array
    {
        return $this->grantsForUserId($user->id);
    }

    /** @return list<string> */
    public function grantsForUserId(string $userId): array
    {
        $keys = DB::table('user_permissions')->where('user_id', $userId)->pluck('permission_key')->all();
        sort($keys, SORT_STRING);

        return $keys;
    }

    /**
     * Idempotent: a repeated or concurrent grant of the same key leaves one row
     * (the unique key, not a check-then-insert). A missing user or grantor fails
     * on its foreign key.
     *
     * @throws ValidationFailed UNKNOWN_PERMISSION
     */
    public function grant(string $userId, PermissionKey|string $key, string $grantedBy): void
    {
        $key = $this->knownKey($key);

        // ON DUPLICATE KEY (not INSERT IGNORE): IGNORE would also turn a foreign
        // key failure into a silent warning.
        DB::insert(
            'INSERT INTO user_permissions (id, user_id, permission_key, granted_by) VALUES (?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE id = id',
            [(string) Str::orderedUuid(), $userId, $key, $grantedBy],
        );
        $this->forget($userId);
    }

    /** Revoking a key that is not held is a no-op. */
    public function revoke(string $userId, PermissionKey|string $key): void
    {
        DB::table('user_permissions')
            ->where('user_id', $userId)
            ->where('permission_key', $key instanceof PermissionKey ? $key->value : $key)
            ->delete();
        $this->forget($userId);
    }

    private function knownKey(PermissionKey|string $key): string
    {
        $value = $key instanceof PermissionKey ? $key->value : $key;

        if (PermissionKey::tryFrom($value) === null || ! Permission::query()->whereKey($value)->exists()) {
            throw ValidationFailed::withCode('UNKNOWN_PERMISSION', 'This permission does not exist.', [
                ['field' => 'permission_key', 'message' => 'Unknown permission.'],
            ]);
        }

        return $value;
    }
}
