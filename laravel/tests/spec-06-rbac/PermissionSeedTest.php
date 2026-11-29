<?php

use App\Enums\PermissionKey;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

/*
| Spec 02 acceptance 1, 7, 8 and tests 6, 7 (port of legacy
| spec-06-rbac/permissions.seed.test.ts).
|
| MATRIX is transcribed from 06-rbac.md §5.18 independently of PermissionSeeder.
| That duplication is the point: if someone edits a tier in the seeder, or adds
| a key without a matrix row, the two disagree and this fails. §5.18 wins.
*/

uses(RefreshDatabase::class);

/** key => [Admin tier, Manager tier], verbatim from the §5.18 table. */
const MATRIX = [
    'dashboard.view' => ['YES', 'YES'],
    'analytics.view' => ['YES', 'ASSIGNED'],
    'audit.view' => ['YES', 'ASSIGNED'],
    'product.create' => ['YES', 'YES'],
    'product.update' => ['YES', 'YES'],
    'product.delete' => ['YES', 'ASSIGNED'],
    'category.manage' => ['YES', 'YES'],
    'product.image.manage' => ['YES', 'YES'],
    'product.attribute.manage' => ['YES', 'YES'],
    'product.variant.manage' => ['YES', 'YES'],
    'product.price.manage' => ['YES', 'YES'],
    'inventory.manage' => ['YES', 'YES'],
    'product.visibility.manage' => ['YES', 'YES'],
    'order.view' => ['YES', 'YES'],
    'order.update' => ['YES', 'ASSIGNED'],
    'order.confirm' => ['YES', 'YES'],
    'order.cancel' => ['YES', 'ASSIGNED'],
    'payment.view' => ['YES', 'YES'],
    'payment.verify' => ['YES', 'YES'],
    'payment.reject' => ['YES', 'YES'],
    'payment.review' => ['YES', 'YES'],
    'order.cod.confirm' => ['YES', 'YES'],
    'customer.view' => ['YES', 'YES'],
    'customer.update' => ['YES', 'ASSIGNED'],
    'customer.risk.check' => ['YES', 'YES'],
    'shipment.view' => ['YES', 'YES'],
    'shipment.create' => ['YES', 'YES'],
    'courier.select' => ['YES', 'YES'],
    'shipment.track' => ['YES', 'YES'],
    'shipment.retry' => ['YES', 'YES'],
    'shipment.courier.change' => ['YES', 'YES'],
    'courier.manage' => ['YES', 'ASSIGNED'],
    'cms.manage' => ['YES', 'ASSIGNED'],
    'user.manager.create' => ['YES', 'NO'],
    'user.manager.update' => ['YES', 'NO'],
    'user.manager.delete' => ['YES', 'NO'],
    'permission.assign' => ['YES', 'NO'],
    'role.manage' => ['YES', 'NO'],
    'permission.manage' => ['YES', 'NO'],
    'system.configure' => ['YES', 'NO'],
    'rbac.configure' => ['YES', 'NO'],
    'coupon.view' => ['YES', 'YES'],
    'coupon.create' => ['YES', 'ASSIGNED'],
    'coupon.update' => ['YES', 'ASSIGNED'],
    'coupon.status' => ['YES', 'ASSIGNED'],
    'coupon.delete' => ['YES', 'ASSIGNED'],
    'coupon.usage.view' => ['YES', 'YES'],
];

/** §5.17: the administrative half of the operational/administrative split. */
const ADMINISTRATIVE = [
    'permission.assign', 'permission.manage', 'rbac.configure', 'role.manage', 'system.configure',
    'user.manager.create', 'user.manager.delete', 'user.manager.update',
];

function seededPermissions(): array
{
    return DB::table('permissions')->get()->keyBy('key')->all();
}

it('seeds exactly 47 rows from migrate alone (acceptance 7)', function () {
    expect(DB::table('permissions')->count())->toBe(47)
        ->and(MATRIX)->toHaveCount(47);
});

it('matches the §5.18 matrix row', function (string $key, array $tiers) {
    $row = seededPermissions()[$key] ?? null;

    expect($row)->not->toBeNull("permission {$key} is missing from the seed")
        ->and([$row->admin_tier, $row->manager_tier])->toBe($tiers);
})->with(fn () => array_map(null, array_keys(MATRIX), array_values(MATRIX)));

it('seeds no key the §5.18 matrix does not list', function () {
    expect(array_values(array_diff(array_keys(seededPermissions()), array_keys(MATRIX))))->toBe([]);
});

it('marks exactly the §5.17 administrative permissions', function () {
    $flagged = DB::table('permissions')->where('is_administrative', true)->pluck('key')->sort()->values()->all();

    expect($flagged)->toBe(ADMINISTRATIVE);
});

it('keeps courier.manage and courier.select distinct (acceptance 8, test 7)', function () {
    $tiers = DB::table('permissions')->whereIn('key', ['courier.manage', 'courier.select'])->pluck('manager_tier', 'key')->all();

    expect($tiers)->toBe(['courier.manage' => 'ASSIGNED', 'courier.select' => 'YES']);
});

it('spot-checks the acceptance 7 keys', function () {
    $tiers = DB::table('permissions')->pluck('manager_tier', 'key');

    expect($tiers['cms.manage'])->toBe('ASSIGNED')
        ->and($tiers['order.confirm'])->toBe('YES')
        ->and($tiers['user.manager.create'])->toBe('NO');
});

it('is idempotent: db:seed and the seeder again change nothing (acceptance 1)', function () {
    $before = DB::table('permissions')->orderBy('key')->get()->map(fn ($r) => (array) $r)->all();

    Artisan::call('db:seed', ['--force' => true]);
    $this->seed(PermissionSeeder::class);

    expect(DB::table('permissions')->orderBy('key')->get()->map(fn ($r) => (array) $r)->all())->toBe($before);
});

it('restores a tampered tier to the §5.18 value when re-run', function () {
    DB::table('permissions')->where('key', 'cms.manage')->update(['manager_tier' => 'YES']);

    $this->seed(PermissionSeeder::class);

    expect(DB::table('permissions')->where('key', 'cms.manage')->value('manager_tier'))->toBe('ASSIGNED');
});

it('has a PermissionKey enum case for exactly the seeded keys', function () {
    $enum = array_map(fn ($c) => $c->value, PermissionKey::cases());
    sort($enum);

    expect($enum)->toBe(DB::table('permissions')->pluck('key')->sort()->values()->all());
});
