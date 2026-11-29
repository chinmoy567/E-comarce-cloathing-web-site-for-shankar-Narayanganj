<?php

use Database\Seeders\GeographySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\RawSql;

/*
| Port of the schema and seed cases of legacy shared/geography.repository.test.ts
| (cases 6 to 10). The read functions (list divisions / districts / upazilas,
| unknown vs childless parent) belong to GeographyService and are ported with
| it in a later step.
*/

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->seeded = (new GeographySeeder)->run();
});

function geoId(string $table, string $name, ?string $parentColumn = null, ?string $parentId = null): string
{
    return DB::table($table)->where('name', $name)
        ->when($parentColumn, fn ($q) => $q->where($parentColumn, $parentId))
        ->value('id');
}

function customerAt(string $phone, ?string $division, ?string $district, ?string $upazila): Closure
{
    return fn () => RawSql::insertCustomer($phone, [
        'division' => 'Chattogram', 'district' => 'Cumilla', 'area_unit_type' => 'UPAZILA', 'area_unit_name' => 'Daudkandi',
        'ward_unit_type' => 'UNION', 'ward_unit_name' => 'Union X',
        'division_id' => $division, 'district_id' => $district, 'upazila_id' => $upazila,
    ]);
}

it('loads the official counts with no inconsistent rows', function () {
    $inconsistent = DB::selectOne('SELECT COUNT(*) AS n FROM geo_upazilas u JOIN geo_districts t ON t.id = u.district_id WHERE t.division_id <> u.division_id')->n;

    expect($this->seeded)->toMatchArray(['divisions' => 8, 'districts' => 64, 'upazilas' => 507, 'version' => 'v03'])
        ->and(DB::table('geo_divisions')->count())->toBe(8)
        ->and(DB::table('geo_districts')->count())->toBe(64)
        ->and(DB::table('geo_upazilas')->count())->toBe(507)
        ->and((int) $inconsistent)->toBe(0);
});

it('is idempotent: a second seed changes no counts and no ids', function () {
    $before = DB::table('geo_upazilas')->orderBy('pcode')->pluck('id', 'pcode')->all();

    $result = (new GeographySeeder)->run();

    expect($result)->toMatchArray(['divisions' => 8, 'districts' => 64, 'upazilas' => 507])
        ->and(DB::table('geo_upazilas')->orderBy('pcode')->pluck('id', 'pcode')->all())->toBe($before);
});

it('refuses a duplicate pcode and a duplicate name within one parent', function () {
    $dhaka = geoId('geo_divisions', 'Dhaka');

    RawSql::assertRejected(fn () => RawSql::insertRow('geo_divisions', ['pcode' => 'BD30', 'name' => 'Other']), RawSql::DUPLICATE_KEY, 'geo_divisions_pcode_key');
    RawSql::assertRejected(fn () => RawSql::insertRow('geo_districts', ['pcode' => 'BD3099', 'name' => 'Gazipur', 'division_id' => $dhaka]), RawSql::DUPLICATE_KEY, 'geo_districts_division_name_key');
});

it('refuses a pcode in the wrong format, including lower case', function (string $pcode) {
    RawSql::assertRejected(fn () => RawSql::insertRow('geo_divisions', ['pcode' => $pcode, 'name' => 'New']), RawSql::CHECK_VIOLATION, 'geo_divisions_pcode_format');
})->with(['bd99', 'BD9', 'XX99']);

it('refuses an upazila whose district and division are not a real pair', function () {
    $cumilla = geoId('geo_districts', 'Cumilla');
    $dhaka = geoId('geo_divisions', 'Dhaka');

    RawSql::assertRejected(
        fn () => RawSql::insertRow('geo_upazilas', ['pcode' => 'BD99999999', 'name' => 'Nowhere', 'district_id' => $cumilla, 'division_id' => $dhaka]),
        RawSql::FK_PARENT_MISSING,
        'geo_upazilas_district_division_fkey',
    );
});

it('accepts a consistent customer address and rejects an inconsistent one', function () {
    $chattogram = geoId('geo_divisions', 'Chattogram');
    $dhaka = geoId('geo_divisions', 'Dhaka');
    $cumilla = geoId('geo_districts', 'Cumilla', 'division_id', $chattogram);
    $daudkandi = geoId('geo_upazilas', 'Daudkandi', 'district_id', $cumilla);
    $gazipur = geoId('geo_districts', 'Gazipur', 'division_id', $dhaka);

    customerAt('01711111111', $chattogram, $cumilla, $daudkandi)();

    // Cumilla claimed to be in Dhaka division.
    RawSql::assertRejected(customerAt('01711111112', $dhaka, $cumilla, null), RawSql::FK_PARENT_MISSING, 'customers_district_division_fkey');
    // Daudkandi claimed to be in Gazipur district.
    RawSql::assertRejected(customerAt('01711111113', $dhaka, $gazipur, $daudkandi), RawSql::FK_PARENT_MISSING, 'customers_upazila_district_fkey');

    expect(DB::table('customers')->count())->toBe(1);
});

it('fills the geography ids top-down only', function () {
    $chattogram = geoId('geo_divisions', 'Chattogram');
    $cumilla = geoId('geo_districts', 'Cumilla');

    customerAt('01711111114', $chattogram, null, null)();
    customerAt('01711111115', null, null, null)();

    RawSql::assertRejected(customerAt('01711111116', null, $cumilla, null), RawSql::CHECK_VIOLATION, 'customers_geography_chain');
});

it('refuses to delete a division that still has districts', function () {
    RawSql::assertRejected(fn () => DB::table('geo_divisions')->where('name', 'Dhaka')->delete(), RawSql::FK_ROW_REFERENCED, 'geo_districts_division_id_fkey');
});
