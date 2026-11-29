<?php

use App\Enums\PermissionKey;
use App\Enums\PermissionTier;
use App\Exceptions\ValidationFailed;
use App\Models\User;
use App\Services\Auth\PermissionService;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

/*
| Spec 02 PermissionService (port of legacy spec-06-rbac/permissions.repository
| .test.ts, except the concurrent-grant case, which is in
| PermissionGrantConcurrencyTest). This layer only stores grants; "may this
| user do X?" is spec 03. What must hold here: a grant is idempotent by
| construction, an unknown key cannot be granted, a deleted account takes its
| grants with it, and a granted catalogue row cannot be deleted.
*/

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->permissions = app(PermissionService::class);
    $this->admin = User::factory()->admin()->create();
    $this->manager = User::factory()->create(['created_by' => $this->admin->id]);
});

describe('listAll (§5.18)', function () {
    it('returns the whole seeded catalogue in key order', function () {
        $keys = $this->permissions->listAll()->pluck('key')->all();
        $sorted = $keys;
        sort($sorted, SORT_STRING);

        expect($keys)->toHaveCount(47)->toBe($sorted);
    });

    it('carries the tiers, label and administrative flag through as enums/booleans', function () {
        $all = $this->permissions->listAll()->keyBy('key');

        expect($all->every(fn ($p) => $p->admin_tier === PermissionTier::YES))->toBeTrue()
            ->and($all['order.confirm']->manager_tier)->toBe(PermissionTier::YES)
            ->and($all['cms.manage']->manager_tier)->toBe(PermissionTier::ASSIGNED)
            ->and($all['user.manager.create']->manager_tier)->toBe(PermissionTier::NO)
            ->and($all['user.manager.create']->is_administrative)->toBeTrue()
            ->and($all['order.confirm']->is_administrative)->toBeFalse()
            ->and($all['cms.manage']->label)->toBe('CMS Management');
    });
});

describe('grant', function () {
    it('records a grant that grantsFor reads back, with the grantor', function () {
        $this->permissions->grant($this->manager->id, PermissionKey::ORDER_CANCEL, $this->admin->id);

        expect($this->permissions->grantsFor($this->manager))->toBe(['order.cancel'])
            ->and(DB::table('user_permissions')->where('user_id', $this->manager->id)->value('granted_by'))->toBe($this->admin->id);
    });

    it('is idempotent: re-granting adds no second row', function () {
        $this->permissions->grant($this->manager->id, 'order.cancel', $this->admin->id);
        $this->permissions->grant($this->manager->id, 'order.cancel', $this->admin->id);

        expect(DB::table('user_permissions')->where('user_id', $this->manager->id)->count())->toBe(1);
    });

    it('rejects a key that is not in the catalogue with 400 UNKNOWN_PERMISSION', function () {
        try {
            $this->permissions->grant($this->manager->id, 'orders.delete.everything', $this->admin->id);
            $this->fail('expected UNKNOWN_PERMISSION');
        } catch (ValidationFailed $e) {
            expect($e->clientCode())->toBe('UNKNOWN_PERMISSION')->and($e->status())->toBe(400);
        }
        expect(DB::table('user_permissions')->where('user_id', $this->manager->id)->count())->toBe(0);
    });

    it('rejects a grant to a user that does not exist (foreign key)', function () {
        expect(fn () => $this->permissions->grant('00000000-0000-4000-8000-000000000000', 'order.cancel', $this->admin->id))
            ->toThrow(QueryException::class, 'user_permissions_user_id_fkey');
    });
});

describe('grantsFor', function () {
    it('returns an empty list for an account with no grants', function () {
        expect($this->permissions->grantsFor($this->manager))->toBe([]);
    });

    it('returns grants in key order and does not leak another user’s', function () {
        $other = User::factory()->create(['created_by' => $this->admin->id]);

        $this->permissions->grant($this->manager->id, 'order.cancel', $this->admin->id);
        $this->permissions->grant($this->manager->id, 'analytics.view', $this->admin->id);
        $this->permissions->grant($other->id, 'coupon.create', $this->admin->id);

        expect($this->permissions->grantsFor($this->manager))->toBe(['analytics.view', 'order.cancel'])
            ->and($this->permissions->grantsFor($other))->toBe(['coupon.create']);
    });
});

describe('revoke', function () {
    it('removes the grant', function () {
        $this->permissions->grant($this->manager->id, 'order.cancel', $this->admin->id);

        $this->permissions->revoke($this->manager->id, PermissionKey::ORDER_CANCEL);

        expect($this->permissions->grantsFor($this->manager))->toBe([]);
    });

    it('is a no-op for a permission that is not held', function () {
        $this->permissions->revoke($this->manager->id, 'order.cancel');

        expect($this->permissions->grantsFor($this->manager))->toBe([]);
    });
});

describe('referential integrity', function () {
    it('deleting an account cascades its grants away', function () {
        $this->permissions->grant($this->manager->id, 'order.cancel', $this->admin->id);

        DB::table('users')->where('id', $this->manager->id)->delete();

        expect(DB::table('user_permissions')->where('user_id', $this->manager->id)->count())->toBe(0);
    });

    it('a catalogue row cannot be deleted while it is granted (ON DELETE RESTRICT)', function () {
        $this->permissions->grant($this->manager->id, 'order.cancel', $this->admin->id);

        expect(fn () => DB::table('permissions')->where('key', 'order.cancel')->delete())
            ->toThrow(QueryException::class, 'user_permissions_permission_key_fkey');
    });
});
