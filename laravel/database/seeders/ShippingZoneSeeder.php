<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Spec 21 starting configuration, copied from the legacy 0018 seed. The amounts
 * (60 / 100 / 120 BDT) are placeholders the client must confirm before launch;
 * they change in the admin UI, not here.
 *
 * Idempotent: zones are inserted only when their code is missing, district rows
 * only when their (district, metro) slot is free, and a rate only for a zone
 * that has none. A second run, or a run after the admin edited the table,
 * changes nothing.
 */
class ShippingZoneSeeder extends Seeder
{
    /** code => [name, is_default, sort_order, flat amount] */
    public const ZONES = [
        'INSIDE_DHAKA' => ['Inside Dhaka', false, 1, '60.00'],
        'DHAKA_SUBURB' => ['Dhaka Suburbs', false, 2, '100.00'],
        'OUTSIDE_DHAKA' => ['Outside Dhaka', true, 3, '120.00'],
    ];

    /** [zone code, district, metro_only] */
    public const DISTRICTS = [
        ['INSIDE_DHAKA', 'Dhaka', true],
        ['DHAKA_SUBURB', 'Dhaka', false],
        ['DHAKA_SUBURB', 'Gazipur', false],
        ['DHAKA_SUBURB', 'Narayanganj', false],
    ];

    public function run(): void
    {
        DB::transaction(function () {
            foreach (self::ZONES as $code => [$name, $isDefault, $sortOrder]) {
                DB::table('shipping_zones')->insertOrIgnore([
                    'id' => (string) Str::uuid(),
                    'code' => $code,
                    'name' => $name,
                    'is_default' => $isDefault,
                    'sort_order' => $sortOrder,
                ]);
            }

            $zoneIds = DB::table('shipping_zones')->pluck('id', 'code');

            foreach (self::DISTRICTS as [$code, $district, $metroOnly]) {
                DB::table('shipping_zone_districts')->insertOrIgnore([
                    'zone_id' => $zoneIds[$code],
                    'district' => $district,
                    'metro_only' => $metroOnly,
                ]);
            }

            foreach (self::ZONES as $code => [, , , $amount]) {
                if (! DB::table('shipping_rates')->where('zone_id', $zoneIds[$code])->exists()) {
                    DB::table('shipping_rates')->insert([
                        'id' => (string) Str::uuid(),
                        'zone_id' => $zoneIds[$code],
                        'strategy' => 'FLAT',
                        'flat_amount' => $amount,
                    ]);
                }
            }
        });
    }
}
