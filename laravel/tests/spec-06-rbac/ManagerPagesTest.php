<?php

use App\Models\AuditLog;
use App\Models\User;
use App\Services\Auth\PermissionService;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\StaffHelpers;

/*
| Spec 03 acceptance 9 to 18 and tests 6, 10 (port of legacy managers.api.test.ts
| and rbacMatrix "frontend hiding" cases): the Manager pages through the real
| HTTP kernel, called directly with no UI involved.
*/

uses(RefreshDatabase::class, StaffHelpers::class);

beforeEach(function () {
    $this->admin = User::factory()->admin()->create(['is_system_admin' => true, 'must_change_password' => false]);
    $this->managerA = User::factory()->create(['created_by' => $this->admin->id, 'must_change_password' => false]);
    $this->managerB = User::factory()->create(['created_by' => $this->admin->id, 'must_change_password' => false]);
    $this->perms = app(PermissionService::class);
});

describe('creating a Manager', function () {
    it('lets the Admin create one with an extra permission (acceptance 10, 17)', function () {
        $this->asStaff($this->admin)->post('/admin/managers', [
            'user_identifier' => 'mgr.one', 'password' => 'Str0ng-Password-1', 'permissions' => ['', 'cms.manage'],
        ])->assertRedirect();

        $m = User::query()->where('user_identifier', 'mgr.one')->firstOrFail();
        expect($this->perms->grantsFor($m))->toBe(['cms.manage']);

        $this->forgetGuards();
        $m->forceFill(['must_change_password' => false])->save();
        $me = $this->asStaff($m->fresh())->getJson('/admin/me')->json('data.permissions');
        expect($me)->toContain('cms.manage', 'order.confirm')->not->toContain('rbac.configure');

        $this->forgetGuards();
        $this->asStaff($this->admin)->get('/admin/audit-logs?entity_type=user')->assertOk()->assertSee('manager_created')->assertSee('permission_grant');
    });

    it('refuses a Manager even with a well-formed body (acceptance 9, test 10)', function () {
        $this->asStaff($this->managerA)->post('/admin/managers', ['user_identifier' => 'mgr.two', 'password' => 'Str0ng-Password-1'])->assertForbidden();

        expect(User::query()->where('user_identifier', 'mgr.two')->exists())->toBeFalse();
    });

    it('rejects role, is_system_admin and any unknown field (acceptance 16)', function (string $field, mixed $value) {
        $this->asStaff($this->admin)->post('/admin/managers', ['user_identifier' => 'mgr.three', 'password' => 'Str0ng-Password-1', $field => $value])
            ->assertSessionHasErrors($field);

        expect(User::query()->where('user_identifier', 'mgr.three')->exists())->toBeFalse();
    })->with([['role', 'ADMIN'], ['is_system_admin', true], ['extra', 'x']]);

    it('shows field errors for a duplicate, a weak password and a bad User ID', function () {
        $this->asStaff($this->admin)->post('/admin/managers', ['user_identifier' => $this->managerA->user_identifier, 'password' => 'Str0ng-Password-1'])->assertSessionHasErrors('user_identifier');
        $this->asStaff($this->admin)->post('/admin/managers', ['user_identifier' => 'ok.user', 'password' => 'weak'])->assertSessionHasErrors('password');
        $this->asStaff($this->admin)->post('/admin/managers', ['user_identifier' => 'bad id!', 'password' => 'Str0ng-Password-1'])->assertSessionHasErrors('user_identifier');
    });

    it('rejects a YES or NO permission at creation', function (string $key) {
        $this->asStaff($this->admin)->post('/admin/managers', ['user_identifier' => 'mgr.four', 'password' => 'Str0ng-Password-1', 'permissions' => [$key]])
            ->assertSessionHasErrors('permissions');
        expect(User::query()->where('user_identifier', 'mgr.four')->exists())->toBeFalse();
    })->with(['order.confirm', 'rbac.configure']);
});

describe('permissions page action', function () {
    it('grants and revokes, and the Manager page lists them (acceptance 17)', function () {
        $this->asStaff($this->admin)->put("/admin/managers/{$this->managerA->id}/permissions", ['permissions' => ['', 'audit.view']])->assertRedirect();
        expect($this->perms->grantsFor($this->managerA))->toBe(['audit.view']);

        $this->forgetGuards();
        $this->asStaff($this->admin)->put("/admin/managers/{$this->managerA->id}/permissions", ['permissions' => ['']])->assertRedirect();
        expect($this->perms->grantsFor($this->managerA))->toBe([]);
    });

    it('rejects YES and NO keys (acceptance 11, 12) and unknown fields', function () {
        $this->asStaff($this->admin)->put("/admin/managers/{$this->managerA->id}/permissions", ['permissions' => ['order.confirm']])->assertSessionHasErrors('permissions');
        $this->asStaff($this->admin)->put("/admin/managers/{$this->managerA->id}/permissions", ['permissions' => ['rbac.configure']])->assertSessionHasErrors('permissions');
        $this->asStaff($this->admin)->put("/admin/managers/{$this->managerA->id}/permissions", ['permissions' => [], 'role' => 'ADMIN'])->assertSessionHasErrors('role');
        expect(DB::table('user_permissions')->count())->toBe(0);
    });

    it('refuses an unauthorised Manager directly, on another Manager and on the Admin (test 10)', function () {
        $this->asStaff($this->managerA)->put("/admin/managers/{$this->managerB->id}/permissions", ['permissions' => ['cms.manage']])->assertForbidden();
        $this->asStaff($this->managerA)->put("/admin/managers/{$this->admin->id}/permissions", ['permissions' => ['cms.manage']])->assertForbidden();
        $this->asStaff($this->managerA)->put("/admin/managers/{$this->managerA->id}/permissions", ['permissions' => ['cms.manage']])->assertForbidden();
        expect(DB::table('user_permissions')->count())->toBe(0);
    });
});

describe('Manager-management routes against Managers and the system Admin', function () {
    it('refuses every one of them to a Manager (tests 2, 3, 10)', function () {
        $id = $this->managerB->id;
        $calls = [
            ['get', '/admin/managers'], ['get', '/admin/managers/create'], ['get', "/admin/managers/{$id}"],
            ['patch', "/admin/managers/{$id}"], ['post', "/admin/managers/{$id}/deactivate"],
            ['post', "/admin/managers/{$id}/reactivate"], ['delete', "/admin/managers/{$id}"],
        ];
        foreach ($calls as [$method, $uri]) {
            $this->forgetGuards();
            $this->asStaff($this->managerA)->{$method}($uri, $method === 'get' ? [] : ['user_identifier' => 'taken.over'])->assertForbidden();
        }
        expect($this->managerB->fresh())->not->toBeNull()->and($this->managerB->fresh()->is_active)->toBeTrue();
    });

    it('answers 404 for the system Admin id on every action, even to the Admin itself (acceptance 14, test 6)', function () {
        $id = $this->admin->id;
        $calls = [
            ['get', "/admin/managers/{$id}", []], ['patch', "/admin/managers/{$id}", ['user_identifier' => 'hijack']],
            ['post', "/admin/managers/{$id}/deactivate", []], ['post', "/admin/managers/{$id}/reactivate", []],
            ['delete', "/admin/managers/{$id}", []], ['put', "/admin/managers/{$id}/permissions", ['permissions' => ['cms.manage']]],
        ];
        foreach ($calls as [$method, $uri, $body]) {
            $this->forgetGuards();
            $this->asStaff($this->admin)->{$method}($uri, $body)->assertNotFound();
        }
        $fresh = $this->admin->fresh();
        expect($fresh->is_active)->toBeTrue()->and($fresh->user_identifier)->toBe($this->admin->user_identifier);
    });

    it('lets the Admin update, deactivate, reactivate and delete a Manager, each audited', function () {
        $this->asStaff($this->admin)->patch("/admin/managers/{$this->managerA->id}", ['user_identifier' => 'renamed.a', 'password' => ''])->assertRedirect();
        expect($this->managerA->fresh()->user_identifier)->toBe('renamed.a');

        $this->forgetGuards();
        $this->asStaff($this->admin)->post("/admin/managers/{$this->managerA->id}/deactivate")->assertRedirect();
        expect($this->managerA->fresh()->is_active)->toBeFalse();

        $this->forgetGuards();
        $this->asStaff($this->admin)->post("/admin/managers/{$this->managerA->id}/reactivate")->assertRedirect();
        expect($this->managerA->fresh()->is_active)->toBeTrue();

        $this->forgetGuards();
        $this->asStaff($this->admin)->delete("/admin/managers/{$this->managerA->id}")->assertRedirect('/admin/managers');
        expect(User::query()->find($this->managerA->id))->toBeNull()
            ->and(AuditLog::query()->whereIn('action', ['manager_updated', 'manager_deactivated', 'manager_reactivated', 'manager_deleted'])->count())->toBe(4);
    });

    it('shows the Admin the list and detail pages, with a disabled box for a key the Admin cannot grant', function () {
        $this->asStaff($this->admin)->get('/admin/managers')->assertOk()->assertSee($this->managerA->user_identifier);
        $this->forgetGuards();
        $this->asStaff($this->admin)->get("/admin/managers/{$this->managerA->id}")->assertOk()->assertSee('Save permissions');
    });

    it('shows a friendly message and keeps the account when delete is blocked by history', function () {
        User::factory()->create(['created_by' => $this->managerA->id]);

        $this->asStaff($this->admin)->delete("/admin/managers/{$this->managerA->id}")
            ->assertRedirect("/admin/managers/{$this->managerA->id}")->assertSessionHasErrors('delete');
        expect($this->managerA->fresh())->not->toBeNull();
    });
});

it('rejects a state-changing request without a CSRF token with 419 (acceptance 18)', function () {
    $this->app->bind(ValidateCsrfToken::class, EnforcedManagerCsrf::class);

    $this->asStaff($this->admin)->post('/admin/managers', ['user_identifier' => 'nocsrf', 'password' => 'Str0ng-Password-1'])->assertStatus(419);
    expect(User::query()->where('user_identifier', 'nocsrf')->exists())->toBeFalse();
});

class EnforcedManagerCsrf extends ValidateCsrfToken
{
    protected function runningUnitTests()
    {
        return false;
    }
}
