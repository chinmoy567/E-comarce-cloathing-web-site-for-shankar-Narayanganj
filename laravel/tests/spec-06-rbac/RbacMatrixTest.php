<?php

use App\Enums\PermissionKey;
use App\Enums\PermissionTier;
use App\Models\User;
use App\Services\Auth\PermissionService;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/*
| Spec 03 tests 1, 8, 14 (port of legacy rbacMatrix.test.ts and
| permissions.service.test.ts). One case per catalogue row, so a failure names
| the exact permission. The permission layer is never mocked: these go through
| the real gates and the real database.
*/

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->perms = app(PermissionService::class);
    $this->admin = User::factory()->admin()->create();
    $this->manager = User::factory()->create(['created_by' => $this->admin->id]);
});

$catalogue = [];
foreach (PermissionSeeder::CATALOGUE as $key => [$label, $managerTier]) {
    $catalogue[$key] = [$key, $managerTier];
}

describe('the §5.18 matrix, one case per permission', function () use ($catalogue) {
    it('lets the Admin do it', function (string $key) {
        expect(Gate::forUser($this->admin)->allows($key))->toBeTrue();
    })->with(array_map(fn ($row) => [$row[0]], $catalogue));

    it('treats a Manager exactly as the tier says', function (string $key, PermissionTier $tier) {
        $gate = fn () => Gate::forUser($this->manager)->allows($key);

        match ($tier) {
            PermissionTier::YES => expect($gate())->toBeTrue(),
            PermissionTier::NO => expect($gate())->toBeFalse(),
            PermissionTier::ASSIGNED => (function () use ($key, $gate) {
                expect($gate())->toBeFalse(); // not granted yet
                $this->perms->grant($this->manager->id, $key, $this->admin->id);
                expect($gate())->toBeTrue(); // granted
            })(),
        };
    })->with($catalogue);
});

it('has a gate for every permission key and the catalogue has no other keys', function () {
    expect(count(PermissionKey::cases()))->toBe(47)->and(count(PermissionSeeder::CATALOGUE))->toBe(47);
});

it('gives a customer nothing, whatever rows exist', function () {
    $customer = User::factory()->customer()->create();

    expect($this->perms->effectiveKeys($customer))->toBe([]);
});

it('ignores a stray grant row for a NO-tier key (test 14)', function () {
    // Written straight to the table, bypassing every check.
    DB::table('user_permissions')->insert([
        'id' => (string) Illuminate\Support\Str::uuid(),
        'user_id' => $this->manager->id,
        'permission_key' => 'user.manager.create',
        'granted_by' => $this->admin->id,
    ]);
    $this->perms->forget($this->manager->id);

    expect($this->perms->effectiveKeys($this->manager))->not->toContain('user.manager.create')
        ->and(Gate::forUser($this->manager)->allows('user.manager.create'))->toBeFalse();
});

it('keeps courier.select and courier.manage independent (test 8)', function () {
    expect(Gate::forUser($this->manager)->allows('courier.select'))->toBeTrue()
        ->and(Gate::forUser($this->manager)->allows('courier.manage'))->toBeFalse();

    $this->perms->grant($this->manager->id, 'courier.manage', $this->admin->id);

    expect(Gate::forUser($this->manager)->allows('courier.manage'))->toBeTrue()
        ->and(Gate::forUser($this->manager)->allows('courier.select'))->toBeTrue();

    $this->perms->revoke($this->manager->id, 'courier.manage');

    expect(Gate::forUser($this->manager)->allows('courier.manage'))->toBeFalse()
        ->and(Gate::forUser($this->manager)->allows('courier.select'))->toBeTrue();
});

it('resolves a revoke on the very next check, with no stale copy', function () {
    $this->perms->grant($this->manager->id, 'cms.manage', $this->admin->id);
    expect($this->perms->allows($this->manager, 'cms.manage'))->toBeTrue();

    DB::table('user_permissions')->where('user_id', $this->manager->id)->delete();
    $this->perms->forget($this->manager->id);

    expect($this->perms->allows($this->manager, 'cms.manage'))->toBeFalse();
});
