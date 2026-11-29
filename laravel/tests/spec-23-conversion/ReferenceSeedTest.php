<?php

use Database\Seeders\CourierSeeder;
use Database\Seeders\ShippingZoneSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

/*
| Reference rows that exist after `php artisan migrate` alone, as the legacy
| migrations seeded them: the courier registry (0014 + 0019 + 0027) and the
| spec 21 starting shipping table (0018). Both seeders must be idempotent and
| must not overwrite what an admin changed later (spec 23 §5.3 imports on top).
*/

uses(RefreshDatabase::class);

it('registers Pathao and Steadfast with their final legacy flags', function () {
    $couriers = DB::table('couriers')->orderBy('display_order')->get()->keyBy('code');

    expect($couriers->keys()->all())->toBe(['PATHAO', 'STEADFAST'])
        ->and((bool) $couriers['PATHAO']->supports_cancel)->toBeFalse()
        ->and((bool) $couriers['PATHAO']->supports_reference_lookup)->toBeFalse()
        ->and((bool) $couriers['STEADFAST']->supports_cancel)->toBeFalse()
        ->and((bool) $couriers['STEADFAST']->supports_reference_lookup)->toBeTrue()
        ->and(json_decode($couriers['PATHAO']->config, true))->toBe([]);
});

it('seeds the three zones, four district rules and one flat rate per zone', function () {
    $zones = DB::table('shipping_zones')->orderBy('sort_order')->get();
    $rates = DB::table('shipping_rates')->join('shipping_zones', 'shipping_zones.id', '=', 'shipping_rates.zone_id')
        ->pluck('flat_amount', 'code')->all();

    expect($zones->pluck('code')->all())->toBe(['INSIDE_DHAKA', 'DHAKA_SUBURB', 'OUTSIDE_DHAKA'])
        ->and($zones->where('is_default', 1)->pluck('code')->all())->toBe(['OUTSIDE_DHAKA'])
        ->and(DB::table('shipping_zone_districts')->count())->toBe(4)
        ->and(collect($rates)->sortKeys()->all())->toBe(['DHAKA_SUBURB' => '100.00', 'INSIDE_DHAKA' => '60.00', 'OUTSIDE_DHAKA' => '120.00']);
});

it('changes nothing when the seeders run again, even after admin edits', function () {
    DB::table('couriers')->where('code', 'STEADFAST')->update(['is_enabled' => false]);
    DB::table('shipping_rates')->insert([
        'id' => (string) Str::uuid(),
        'zone_id' => DB::table('shipping_zones')->where('code', 'INSIDE_DHAKA')->value('id'),
        'strategy' => 'FLAT', 'flat_amount' => 70, 'effective_from' => now()->addSecond(),
    ]);
    $before = [DB::table('couriers')->get(), DB::table('shipping_zones')->get(), DB::table('shipping_zone_districts')->get(), DB::table('shipping_rates')->count()];

    (new CourierSeeder)->run();
    (new ShippingZoneSeeder)->run();

    expect([DB::table('couriers')->get(), DB::table('shipping_zones')->get(), DB::table('shipping_zone_districts')->get(), DB::table('shipping_rates')->count()])
        ->toEqual($before)
        ->and((bool) DB::table('couriers')->where('code', 'STEADFAST')->value('is_enabled'))->toBeFalse();
});
