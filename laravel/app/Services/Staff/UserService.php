<?php

namespace App\Services\Staff;

use App\Enums\UserRole;
use App\Exceptions\Conflict;
use App\Models\User;
use App\Support\Phone;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\UniqueConstraintViolationException;
use InvalidArgumentException;

/**
 * The only writer of the users table outside the system-admin seeder (spec 02).
 * Callers pass an already-hashed password: Hash::make() lives in the auth
 * services (spec 03 / 08), never here.
 *
 * role, customer_id and is_system_admin can be set at creation only (and
 * is_system_admin never): update() refuses them, so no code path can move an
 * account across the customer / back-office boundary (06-rbac §5.19).
 */
final class UserService
{
    private const CREATE_FIELDS = [
        'user_identifier', 'phone_number', 'email', 'customer_id', 'must_change_password', 'created_by',
    ];

    private const UPDATE_FIELDS = [
        'user_identifier', 'email', 'email_verified_at', 'phone_number', 'password_hash', 'is_active', 'must_change_password', 'last_login_at',
    ];

    /**
     * @param  array<string, mixed>  $fields  any of CREATE_FIELDS
     *
     * @throws Conflict USER_IDENTIFIER_EXISTS | USER_PHONE_EXISTS | CUSTOMER_ACCOUNT_EXISTS
     */
    public function create(UserRole $role, string $passwordHash, array $fields = []): User
    {
        $this->assertOnly($fields, self::CREATE_FIELDS);

        $user = new User;
        $user->role = $role;
        $user->password_hash = $passwordHash;
        $user->user_identifier = $fields['user_identifier'] ?? null;
        $user->phone_number = isset($fields['phone_number']) ? Phone::normalize($fields['phone_number']) : null;
        $user->email = $fields['email'] ?? null;
        $user->customer_id = $fields['customer_id'] ?? null;
        $user->must_change_password = (bool) ($fields['must_change_password'] ?? false);
        $user->created_by = $fields['created_by'] ?? null;

        try {
            $user->save();
        } catch (UniqueConstraintViolationException $e) {
            throw self::conflictFor($e);
        }

        return $user->refresh();
    }

    /**
     * @param  array<string, mixed>  $changes  any of UPDATE_FIELDS
     *
     * @throws Conflict USER_PHONE_EXISTS
     */
    public function update(string $id, array $changes): ?User
    {
        $this->assertOnly($changes, self::UPDATE_FIELDS);

        $user = User::query()->find($id);
        if ($user === null) {
            return null;
        }

        if (isset($changes['phone_number'])) {
            $changes['phone_number'] = Phone::normalize($changes['phone_number']);
        }
        foreach ($changes as $field => $value) {
            $user->{$field} = $value;
        }

        try {
            $user->save();
        } catch (UniqueConstraintViolationException $e) {
            throw self::conflictFor($e);
        }

        return $user->refresh();
    }

    public function findById(string $id): ?User
    {
        return User::query()->find($id);
    }

    public function findByUserIdentifier(string $userIdentifier): ?User
    {
        return User::query()->byUserIdentifier($userIdentifier)->first();
    }

    public function findByPhone(string $phone): ?User
    {
        return User::query()->byPhone($phone)->first();
    }

    /** Managers only, newest first. Page and size come from a ListRequest. */
    public function listManagers(int $perPage = 20, int $page = 1): LengthAwarePaginator
    {
        return User::query()->managers()
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate($perPage, ['*'], 'page', $page);
    }

    /** Maps a users unique-key violation to its spec 02 error code. */
    public static function conflictFor(UniqueConstraintViolationException $e): Conflict|UniqueConstraintViolationException
    {
        $message = $e->getMessage();

        return match (true) {
            str_contains($message, 'users_user_identifier_key') => Conflict::withCode('USER_IDENTIFIER_EXISTS', 'This User ID is already in use.'),
            str_contains($message, 'users_phone_number_key') => Conflict::withCode('USER_PHONE_EXISTS', 'An account with this phone number already exists.'),
            str_contains($message, 'users_customer_id_key') => Conflict::withCode('CUSTOMER_ACCOUNT_EXISTS', 'This customer already has an account.'),
            str_contains($message, 'users_single_system_admin_key') => Conflict::withCode('SYSTEM_ADMIN_EXISTS', 'The system Admin account already exists.'),
            default => $e,
        };
    }

    /** A programming error, not user input: Form Requests reject unknown fields before this. */
    private function assertOnly(array $fields, array $allowed): void
    {
        $unknown = array_diff(array_keys($fields), $allowed);
        if ($unknown !== []) {
            throw new InvalidArgumentException('Field(s) not writable here: '.implode(', ', $unknown));
        }
    }
}
