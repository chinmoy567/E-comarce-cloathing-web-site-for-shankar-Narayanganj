<?php

use App\Services\Auth\PermissionService;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

use function Tests\Support\race;

require_once __DIR__.'/../Support/race.php';

/*
| Spec 02 data integrity: UNIQUE (user_id, permission_key) makes concurrent
| grants of one key a no-op rather than duplicate rows (port of the legacy
| "survives concurrent grants" case). Separate processes; no RefreshDatabase,
| so the file creates and removes its own two accounts.
*/

beforeEach(function () {
    Artisan::call('migrate', ['--force' => true]);
    $this->adminId = (string) Str::uuid();
    $this->managerId = (string) Str::uuid();
    DB::table('users')->insert([
        ['id' => $this->adminId, 'role' => 'ADMIN', 'user_identifier' => 'race_admin_'.Str::random(6), 'password_hash' => Hash::make('x'), 'created_by' => null],
        ['id' => $this->managerId, 'role' => 'MANAGER', 'user_identifier' => 'race_mgr_'.Str::random(6), 'password_hash' => Hash::make('x'), 'created_by' => null],
    ]);
});

afterEach(function () {
    $ids = [$this->managerId, $this->adminId];
    // Grants first: granted_by references the Admin without a cascade.
    DB::table('user_permissions')->whereIn('user_id', $ids)->orWhereIn('granted_by', $ids)->delete();
    DB::table('users')->whereIn('id', $ids)->delete();
});

it('leaves exactly one row when the same key is granted concurrently', function () {
    $managerId = $this->managerId;
    $adminId = $this->adminId;
    $grant = function () use ($managerId, $adminId) {
        app(PermissionService::class)->grant($managerId, 'analytics.view', $adminId);

        return 'granted';
    };

    $results = race([$grant, $grant, $grant]);

    expect(collect($results)->where('ok', true))->toHaveCount(3)
        ->and(DB::table('user_permissions')->where('user_id', $managerId)->pluck('permission_key')->all())->toBe(['analytics.view']);
})->group('serial');
