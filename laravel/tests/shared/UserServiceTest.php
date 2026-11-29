<?php

use App\Enums\UserRole;
use App\Exceptions\Conflict;
use App\Models\Customer;
use App\Models\User;
use App\Services\Staff\UserService;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Hash;

/*
| Spec 02 UserService (port of legacy shared/users.repository.test.ts). The
| service is the only way code reaches a login identity, so what it refuses
| matters as much as what it does: no writable role / customer_id /
| is_system_admin after creation, and no password hash in serialized output.
*/

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->users = app(UserService::class);
    $this->customer = Customer::factory()->create(['phone_number' => '01712345678']);
});

/** Asserts $fn throws Conflict with $code (409). */
function expectConflict(Closure $fn, string $code): void
{
    try {
        $fn();
    } catch (Conflict $e) {
        expect($e->clientCode())->toBe($code)->and($e->status())->toBe(409);

        return;
    }
    test()->fail("expected Conflict {$code}");
}

describe('create (§2.8, §2.1)', function () {
    it('creates an Admin identity keyed by user identifier, with default flags', function () {
        $user = $this->users->create(UserRole::ADMIN, 'hash', ['user_identifier' => 'admin01']);

        expect($user->role)->toBe(UserRole::ADMIN)
            ->and($user->user_identifier)->toBe('admin01')
            ->and($user->customer_id)->toBeNull()
            ->and($user->is_system_admin)->toBeFalse()
            ->and($user->is_active)->toBeTrue()
            ->and($user->must_change_password)->toBeFalse();
    });

    it('creates a registered-customer identity bound to its customer row', function () {
        $user = $this->users->create(UserRole::CUSTOMER, 'hash', [
            'phone_number' => '01712345678', 'customer_id' => $this->customer->id,
        ]);

        expect($user->role)->toBe(UserRole::CUSTOMER)
            ->and($user->customer_id)->toBe($this->customer->id)
            ->and($user->user_identifier)->toBeNull()
            ->and($user->customer->is($this->customer))->toBeTrue();
    });

    it('normalizes the phone number before storing it (§2.9.4)', function () {
        $user = $this->users->create(UserRole::CUSTOMER, 'hash', [
            'phone_number' => '+8801712345678', 'customer_id' => $this->customer->id,
        ]);

        expect($user->phone_number)->toBe('01712345678');
    });

    it('rejects a second account on the same mobile number with USER_PHONE_EXISTS (§2.1, test 2)', function () {
        $second = Customer::factory()->create(['phone_number' => '01812345678']);
        $this->users->create(UserRole::CUSTOMER, 'hash', ['phone_number' => '01712345678', 'customer_id' => $this->customer->id]);

        expectConflict(fn () => $this->users->create(UserRole::CUSTOMER, 'hash', [
            'phone_number' => '+8801712345678', 'customer_id' => $second->id,
        ]), 'USER_PHONE_EXISTS');
        expect(User::count())->toBe(1);
    });

    it('rejects a duplicate user identifier with USER_IDENTIFIER_EXISTS', function () {
        $this->users->create(UserRole::MANAGER, 'hash', ['user_identifier' => 'mgr01']);

        expectConflict(fn () => $this->users->create(UserRole::MANAGER, 'hash', ['user_identifier' => 'mgr01']), 'USER_IDENTIFIER_EXISTS');
    });

    it('rejects a second login identity for one customer record (§2.9.8)', function () {
        $this->users->create(UserRole::CUSTOMER, 'hash', ['phone_number' => '01712345678', 'customer_id' => $this->customer->id]);

        expectConflict(fn () => $this->users->create(UserRole::CUSTOMER, 'hash', [
            'phone_number' => '01812345678', 'customer_id' => $this->customer->id,
        ]), 'CUSTOMER_ACCOUNT_EXISTS');
    });

    it('lets the database refuse a malformed role shape (§5.19)', function () {
        expect(fn () => $this->users->create(UserRole::ADMIN, 'hash', ['user_identifier' => 'admin02', 'customer_id' => $this->customer->id]))
            ->toThrow(QueryException::class, 'users_role_shape')
            ->and(fn () => $this->users->create(UserRole::CUSTOMER, 'hash', ['phone_number' => '01912345678']))
            ->toThrow(QueryException::class, 'users_role_shape');
    });

    it('offers no way to mint a system admin (§5.12.3)', function () {
        expect(fn () => $this->users->create(UserRole::ADMIN, 'hash', ['user_identifier' => 'admin03', 'is_system_admin' => true]))
            ->toThrow(InvalidArgumentException::class)
            ->and(User::count())->toBe(0)
            ->and((new User)->isFillable('is_system_admin'))->toBeFalse();
    });
});

describe('lookups', function () {
    it('findByUserIdentifier returns the hash for the auth services', function () {
        $this->users->create(UserRole::MANAGER, 'stored-hash', ['user_identifier' => 'mgr02']);

        expect($this->users->findByUserIdentifier('mgr02')?->password_hash)->toBe('stored-hash');
    });

    it('findByPhone matches any accepted phone format', function (string $input) {
        $this->users->create(UserRole::CUSTOMER, 'hash', ['phone_number' => '01712345678', 'customer_id' => $this->customer->id]);

        expect($this->users->findByPhone($input)?->customer_id)->toBe($this->customer->id);
    })->with(['01712345678', '8801712345678', '+8801712345678']);

    it('never serializes the password hash (§5.12.1)', function () {
        $created = $this->users->create(UserRole::MANAGER, 'stored-hash', ['user_identifier' => 'mgr03']);

        $found = $this->users->findById($created->id);

        expect($found->toArray())->not->toHaveKey('password_hash')
            ->and($found->toJson())->not->toContain('stored-hash');
    });

    it('returns null for identifiers that do not exist', function () {
        expect($this->users->findByUserIdentifier('nobody'))->toBeNull()
            ->and($this->users->findByPhone('01999999999'))->toBeNull()
            ->and($this->users->findById('00000000-0000-4000-8000-000000000000'))->toBeNull();
    });
});

describe('update', function () {
    it('updates the mutable fields', function () {
        $created = $this->users->create(UserRole::MANAGER, 'hash', ['user_identifier' => 'mgr04', 'must_change_password' => true]);
        $when = new DateTimeImmutable('2026-01-01T00:00:00.123456Z');

        $updated = $this->users->update($created->id, [
            'email' => 'mgr04@example.com',
            'is_active' => false,
            'must_change_password' => false,
            'last_login_at' => $when,
        ]);

        expect($updated->email)->toBe('mgr04@example.com')
            ->and($updated->is_active)->toBeFalse()
            ->and($updated->must_change_password)->toBeFalse()
            ->and($updated->last_login_at->format('Y-m-d H:i:s.u'))->toBe('2026-01-01 00:00:00.123456')
            ->and($updated->updated_at->greaterThanOrEqualTo($created->updated_at))->toBeTrue();
    });

    it('refuses to change role, customer_id or is_system_admin', function (string $field, mixed $value) {
        $created = $this->users->create(UserRole::MANAGER, 'hash', ['user_identifier' => 'mgr05']);
        $value = $value === 'CUSTOMER_ID' ? $this->customer->id : $value;

        expect(fn () => $this->users->update($created->id, [$field => $value]))->toThrow(InvalidArgumentException::class);

        $fresh = $created->fresh();
        expect($fresh->role)->toBe(UserRole::MANAGER)
            ->and($fresh->customer_id)->toBeNull()
            ->and($fresh->is_system_admin)->toBeFalse();
    })->with([
        'role' => ['role', 'ADMIN'],
        'customer_id' => ['customer_id', 'CUSTOMER_ID'],
        'is_system_admin' => ['is_system_admin', true],
    ]);

    it('returns null for an unknown id', function () {
        expect($this->users->update('00000000-0000-4000-8000-000000000000', ['is_active' => false]))->toBeNull();
    });

    it('treats an empty change set as a read', function () {
        $created = $this->users->create(UserRole::MANAGER, 'hash', ['user_identifier' => 'mgr06']);

        expect($this->users->update($created->id, [])?->id)->toBe($created->id);
    });
});

describe('listManagers', function () {
    it('returns only MANAGER rows, with the full total', function () {
        $this->users->create(UserRole::ADMIN, 'hash', ['user_identifier' => 'admin10']);
        $this->users->create(UserRole::CUSTOMER, 'hash', ['phone_number' => '01712345678', 'customer_id' => $this->customer->id]);
        foreach (['m1', 'm2', 'm3'] as $id) {
            $this->users->create(UserRole::MANAGER, 'hash', ['user_identifier' => $id]);
        }

        $page = $this->users->listManagers(perPage: 2);

        expect($page->items())->toHaveCount(2)
            ->and(collect($page->items())->every(fn (User $u) => $u->role === UserRole::MANAGER))->toBeTrue()
            ->and($page->total())->toBe(3);
    });

    it('pages without repeating a row', function () {
        foreach (['p1', 'p2', 'p3'] as $id) {
            $this->users->create(UserRole::MANAGER, 'hash', ['user_identifier' => $id]);
        }

        $ids = collect($this->users->listManagers(2, 1)->items())->merge($this->users->listManagers(2, 2)->items())->pluck('id');

        expect($ids)->toHaveCount(3)->and($ids->unique())->toHaveCount(3);
    });
});

describe('password hashing (§11.7)', function () {
    it('uses bcrypt, with cost 12 outside tests', function () {
        expect(config('hashing.driver'))->toBe('bcrypt')
            ->and(File::get(base_path('.env.example')))->toContain('BCRYPT_ROUNDS=12')
            ->and(Hash::info(Hash::make('x'))['algoName'])->toBe('bcrypt');
    });
});
