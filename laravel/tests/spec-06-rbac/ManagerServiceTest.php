<?php

use App\Enums\ActorType;
use App\Enums\UserRole;
use App\Exceptions\Conflict;
use App\Exceptions\Forbidden;
use App\Exceptions\NotFound;
use App\Exceptions\ValidationFailed;
use App\Models\AuditLog;
use App\Models\User;
use App\Services\Auth\PermissionService;
use App\Services\Staff\ManagerService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\Support\StaffHelpers;

/*
| Spec 03 tests 2 to 6 and 9 (port of legacy managers.service.test.ts): the
| Manager rules at service level, below the HTTP layer, so they hold even if a
| route is ever wired without its can: middleware.
*/

uses(RefreshDatabase::class, StaffHelpers::class);

beforeEach(function () {
    $this->service = app(ManagerService::class);
    $this->perms = app(PermissionService::class);
    $this->admin = User::factory()->admin()->create(['is_system_admin' => true]);
    $this->managerA = User::factory()->create(['created_by' => $this->admin->id]);
    $this->managerB = User::factory()->create(['created_by' => $this->admin->id]);
});

function expectCode(Closure $fn, string $class, ?string $code = null): void
{
    try {
        $fn();
    } catch (Throwable $e) {
        expect($e)->toBeInstanceOf($class);
        if ($code !== null) {
            expect($e->clientCode())->toBe($code);
        }

        return;
    }
    test()->fail("Expected {$class} but nothing was thrown.");
}

function auditActions(string $entityId): array
{
    return AuditLog::query()->where('entity_id', $entityId)->orderBy('created_at')->orderBy('id')->pluck('action')->all();
}

describe('create', function () {
    it('lets the Admin create a Manager, with its grants and audit rows', function () {
        $m = $this->service->create($this->admin, 'new.manager', 'Str0ng-Password-1', ['cms.manage']);

        expect($m->role)->toBe(UserRole::MANAGER)
            ->and($m->is_system_admin)->toBeFalse()
            ->and($m->must_change_password)->toBeTrue()
            ->and(Hash::check('Str0ng-Password-1', $m->password_hash))->toBeTrue()
            ->and($this->perms->grantsFor($m))->toBe(['cms.manage']);

        $rows = AuditLog::query()->where('entity_id', $m->id)->get();
        expect($rows->pluck('action')->sort()->values()->all())->toBe(['manager_created', 'permission_grant'])
            ->and($rows->every(fn ($r) => $r->actor_user_id === $this->admin->id && $r->actor_type === ActorType::USER))->toBeTrue()
            ->and($rows->firstWhere('action', 'manager_created')->new_value['actor'])->toBe($this->admin->user_identifier);
    });

    it('refuses a Manager actor, and writes nothing (§5.14 rule 2)', function () {
        expectCode(fn () => $this->service->create($this->managerA, 'x.manager', 'Str0ng-Password-1'), Forbidden::class, 'FORBIDDEN');

        expect(User::query()->where('user_identifier', 'x.manager')->exists())->toBeFalse();
    });

    it('rejects a YES-tier and a NO-tier key as PERMISSION_NOT_ASSIGNABLE', function (string $key) {
        expectCode(fn () => $this->service->create($this->admin, 'y.manager', 'Str0ng-Password-1', [$key]), ValidationFailed::class, 'PERMISSION_NOT_ASSIGNABLE');

        expect(User::query()->where('user_identifier', 'y.manager')->exists())->toBeFalse();
    })->with(['order.confirm', 'rbac.configure', 'user.manager.create']);

    it('rejects an unknown key', function () {
        expectCode(fn () => $this->service->create($this->admin, 'z.manager', 'Str0ng-Password-1', ['no.such.key']), ValidationFailed::class, 'UNKNOWN_PERMISSION');
    });

    it('rejects a weak password with WEAK_PASSWORD', function (string $weak) {
        expectCode(fn () => $this->service->create($this->admin, 'w.manager', $weak), ValidationFailed::class, 'WEAK_PASSWORD');
    })->with(['short1A', 'onlyletterslonglong', '1234567890123456']);

    it('rejects a duplicate User ID, whatever the letter case', function () {
        expectCode(fn () => $this->service->create($this->admin, strtoupper($this->managerA->user_identifier), 'Str0ng-Password-1'), Conflict::class, 'USER_IDENTIFIER_EXISTS');
    });

    it('refuses to grant a key the actor does not hold, at create time, writing no rows (§5.15 rule 6)', function () {
        // An Admin whose own catalogue row for this key is not YES.
        DB::table('permissions')->where('key', 'cms.manage')->update(['admin_tier' => 'NO']);

        expectCode(fn () => $this->service->create($this->admin, 'v.manager', 'Str0ng-Password-1', ['cms.manage']), Forbidden::class, 'CANNOT_GRANT_UNHELD_PERMISSION');

        expect(User::query()->where('user_identifier', 'v.manager')->exists())->toBeFalse()
            ->and(DB::table('user_permissions')->where('permission_key', 'cms.manage')->count())->toBe(0);
    });
});

describe('update', function () {
    it('renames a Manager, records previous and new values, and never the password', function () {
        $this->service->update($this->admin, $this->managerA->id, ['user_identifier' => 'renamed.mgr', 'password' => 'An0ther-Strong-Pass']);

        $row = AuditLog::query()->where('entity_id', $this->managerA->id)->where('action', 'manager_updated')->firstOrFail();
        expect($row->previous_value)->toBe(['user_identifier' => $this->managerA->user_identifier])
            ->and($row->new_value['user_identifier'])->toBe('renamed.mgr')
            ->and($row->new_value['password_changed'])->toBeTrue()
            ->and(json_encode($row->new_value))->not->toContain('An0ther-Strong-Pass');

        $fresh = $this->managerA->fresh();
        expect(Hash::check('An0ther-Strong-Pass', $fresh->password_hash))->toBeTrue()
            ->and($fresh->must_change_password)->toBeTrue();
    });

    it('treats the system Admin id as not found, even for the Admin itself (§5.12.3)', function () {
        expectCode(fn () => $this->service->update($this->admin, $this->admin->id, ['user_identifier' => 'hijack']), NotFound::class);

        expect($this->admin->fresh()->user_identifier)->toBe($this->admin->user_identifier);
    });

    it('treats a customer id as not found', function () {
        $customer = User::factory()->customer()->create();

        expectCode(fn () => $this->service->update($this->admin, $customer->id, ['user_identifier' => 'x.y.z']), NotFound::class);
    });

    it('refuses a Manager acting on itself (§5.15 rule 4)', function () {
        expectCode(fn () => $this->service->update($this->managerA, $this->managerA->id, ['user_identifier' => 'me.again']), Forbidden::class, 'CANNOT_MODIFY_SELF');
    });

    it('refuses a Manager acting on another Manager, or on the Admin (§5.11, §5.14)', function () {
        expectCode(fn () => $this->service->update($this->managerA, $this->managerB->id, ['user_identifier' => 'taken.over']), Forbidden::class, 'FORBIDDEN');
        expectCode(fn () => $this->service->update($this->managerA, $this->admin->id, ['user_identifier' => 'taken.over']), NotFound::class);
    });

    it('ends the Manager\'s sessions when the password changes', function () {
        DB::table('sessions')->insert(['id' => 'sess-1', 'user_id' => $this->managerA->id, 'payload' => '', 'last_activity' => time()]);

        $this->service->update($this->admin, $this->managerA->id, ['password' => 'An0ther-Strong-Pass']);

        expect($this->sessionRowsFor($this->managerA->id))->toBe(0);
    });
});

describe('deactivate, reactivate and delete', function () {
    it('deactivates and reactivates, each audited, and ends the sessions on deactivate', function () {
        DB::table('sessions')->insert(['id' => 'sess-2', 'user_id' => $this->managerA->id, 'payload' => '', 'last_activity' => time()]);

        $this->service->deactivate($this->admin, $this->managerA->id);
        expect($this->managerA->fresh()->is_active)->toBeFalse()->and($this->sessionRowsFor($this->managerA->id))->toBe(0);

        $this->service->reactivate($this->admin, $this->managerA->id);
        expect($this->managerA->fresh()->is_active)->toBeTrue()
            ->and(auditActions($this->managerA->id))->toBe(['manager_deactivated', 'manager_reactivated']);
    });

    it('refuses a Manager actor and the system Admin id for every one of the three actions', function (string $action) {
        expectCode(fn () => $this->service->{$action}($this->managerA, $this->managerB->id), Forbidden::class, 'FORBIDDEN');
        expectCode(fn () => $this->service->{$action}($this->admin, $this->admin->id), NotFound::class);
        expectCode(fn () => $this->service->{$action}($this->managerA, $this->managerA->id), Forbidden::class, 'CANNOT_MODIFY_SELF');

        expect($this->admin->fresh()->is_active)->toBeTrue()->and($this->managerB->fresh())->not->toBeNull();
    })->with(['deactivate', 'reactivate', 'delete']);

    it('deletes a Manager with an audit row that keeps the identifier, and the audit trail survives (open question 5)', function () {
        $this->service->setPermissions($this->admin, $this->managerA->id, ['cms.manage']);
        $identifier = $this->managerA->user_identifier;
        $id = $this->managerA->id;

        $this->service->delete($this->admin, $id);

        expect(User::query()->find($id))->toBeNull()
            ->and(DB::table('user_permissions')->where('user_id', $id)->count())->toBe(0);

        $deleted = AuditLog::query()->where('entity_id', $id)->where('action', 'manager_deleted')->firstOrFail();
        expect($deleted->previous_value)->toEqual(['user_identifier' => $identifier, 'role' => 'MANAGER'])
            ->and(AuditLog::query()->where('entity_id', $id)->count())->toBeGreaterThan(1);
    });

    it('keeps audit rows the deleted Manager acted in, with the actor cleared (not blocked)', function () {
        AuditLog::query()->forceCreate([
            'entity_type' => 'user', 'entity_id' => $this->managerB->id, 'action' => 'sample',
            'actor_user_id' => $this->managerA->id, 'actor_type' => ActorType::USER,
        ]);

        $this->service->delete($this->admin, $this->managerA->id);

        $row = AuditLog::query()->where('action', 'sample')->firstOrFail();
        expect($row->actor_user_id)->toBeNull();
    });

    it('answers MANAGER_HAS_HISTORY when other records still point at the account, and changes nothing', function () {
        // Another account was created by this Manager: users.created_by blocks the delete.
        User::factory()->create(['created_by' => $this->managerA->id]);

        expectCode(fn () => $this->service->delete($this->admin, $this->managerA->id), Conflict::class, 'MANAGER_HAS_HISTORY');

        expect($this->managerA->fresh())->not->toBeNull()
            ->and(AuditLog::query()->where('entity_id', $this->managerA->id)->where('action', 'manager_deleted')->exists())->toBeFalse();
    });
});

describe('setPermissions', function () {
    it('grants and revokes by replacing the set, each change audited with its actor (rule 10)', function () {
        $this->service->setPermissions($this->admin, $this->managerA->id, ['cms.manage', 'audit.view']);
        expect($this->perms->grantsFor($this->managerA))->toBe(['audit.view', 'cms.manage']);

        $this->service->setPermissions($this->admin, $this->managerA->id, ['audit.view']);
        expect($this->perms->grantsFor($this->managerA))->toBe(['audit.view']);

        $rows = AuditLog::query()->where('entity_id', $this->managerA->id)->orderBy('created_at')->orderBy('id')->get();
        expect($rows->pluck('action')->all())->toBe(['permission_grant', 'permission_grant', 'permission_revoke']);

        $revoke = $rows->last();
        expect($revoke->previous_value)->toBe(['permission' => 'cms.manage'])
            ->and($revoke->actor_user_id)->toBe($this->admin->id)
            ->and($rows->first()->new_value['permission'])->toBeIn(['cms.manage', 'audit.view']);
    });

    it('is idempotent: the same set twice changes nothing the second time', function () {
        $this->service->setPermissions($this->admin, $this->managerA->id, ['cms.manage']);
        $before = AuditLog::query()->count();

        $this->service->setPermissions($this->admin, $this->managerA->id, ['cms.manage']);

        expect(AuditLog::query()->count())->toBe($before)->and(DB::table('user_permissions')->count())->toBe(1);
    });

    it('rejects YES and NO keys with PERMISSION_NOT_ASSIGNABLE (acceptance 11, 12)', function (string $key) {
        expectCode(fn () => $this->service->setPermissions($this->admin, $this->managerA->id, [$key]), ValidationFailed::class, 'PERMISSION_NOT_ASSIGNABLE');
    })->with(['order.confirm', 'rbac.configure']);

    it('refuses a Manager who lacks permission.assign, on the Admin, on another Manager and on itself', function () {
        expectCode(fn () => $this->service->setPermissions($this->managerA, $this->managerB->id, ['cms.manage']), Forbidden::class, 'FORBIDDEN');
        expectCode(fn () => $this->service->setPermissions($this->managerA, $this->admin->id, ['cms.manage']), Forbidden::class, 'FORBIDDEN');
        expectCode(fn () => $this->service->setPermissions($this->managerA, $this->managerA->id, ['cms.manage']), Forbidden::class, 'FORBIDDEN');

        expect(DB::table('user_permissions')->count())->toBe(0);
    });

    it('refuses self-grant even when the actor somehow holds permission.assign (§5.15 rule 4)', function () {
        // permission.assign is NO for Managers; a stray row must not make it usable.
        DB::table('user_permissions')->insert(['id' => (string) Illuminate\Support\Str::uuid(), 'user_id' => $this->managerA->id, 'permission_key' => 'permission.assign', 'granted_by' => $this->admin->id]);
        $this->perms->forget($this->managerA->id);

        expectCode(fn () => $this->service->setPermissions($this->managerA, $this->managerA->id, ['cms.manage']), Forbidden::class, 'FORBIDDEN');
    });

    it('never lets an actor hand out a key it does not hold: the call fails and no row is written (rule 6, test 5)', function () {
        DB::table('permissions')->where('key', 'analytics.view')->update(['admin_tier' => 'NO']);
        $this->perms->forget($this->admin->id);

        expectCode(fn () => $this->service->setPermissions($this->admin, $this->managerA->id, ['analytics.view']), Forbidden::class, 'CANNOT_GRANT_UNHELD_PERMISSION');

        expect(DB::table('user_permissions')->count())->toBe(0)
            ->and(AuditLog::query()->where('action', 'permission_grant')->count())->toBe(0);
    });

    it('does not let an actor revoke a key it does not hold either', function () {
        $this->service->setPermissions($this->admin, $this->managerA->id, ['analytics.view']);
        DB::table('permissions')->where('key', 'analytics.view')->update(['admin_tier' => 'NO']);
        $this->perms->forget($this->admin->id);

        expectCode(fn () => $this->service->setPermissions($this->admin, $this->managerA->id, []), Forbidden::class, 'CANNOT_GRANT_UNHELD_PERMISSION');

        expect($this->perms->grantsFor($this->managerA))->toBe(['analytics.view']);
    });

    it('treats the system Admin id as not found (§5.12.3)', function () {
        expectCode(fn () => $this->service->setPermissions($this->admin, $this->admin->id, ['cms.manage']), NotFound::class);
    });
});

it('has no code path that sets a role: the only creatable role is MANAGER and the service has no role argument', function () {
    $m = $this->service->create($this->admin, 'only.manager', 'Str0ng-Password-1');
    $params = array_map(fn ($p) => $p->getName(), (new ReflectionMethod(ManagerService::class, 'create'))->getParameters());

    expect($m->role)->toBe(UserRole::MANAGER)
        ->and($params)->not->toContain('role')
        ->and(User::query()->where('role', 'ADMIN')->count())->toBe(1);
});
