<?php

namespace App\Services\Auth;

use App\Enums\PermissionKey;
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
    }

    /** Revoking a key that is not held is a no-op. */
    public function revoke(string $userId, PermissionKey|string $key): void
    {
        DB::table('user_permissions')
            ->where('user_id', $userId)
            ->where('permission_key', $key instanceof PermissionKey ? $key->value : $key)
            ->delete();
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
