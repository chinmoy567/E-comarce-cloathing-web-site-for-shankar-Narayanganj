<?php

use App\Enums\AreaUnitType;
use App\Enums\WardUnitType;
use App\Services\Customers\CustomerService;
use App\Support\CustomerAddress;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

use function Tests\Support\race;

require_once __DIR__.'/../Support/race.php';

/*
| Spec 02 acceptance 10 and test 3: one customer record per phone number, under
| real concurrency (separate PHP processes, separate MySQL connections). This is
| what keeps guest order history, the risk-check cache and per-customer coupon
| limits on one row. No RefreshDatabase: the workers must see committed rows,
| so this file cleans up its own phone numbers.
*/

const RACE_PHONES = ['01755555555', '01766666666'];

beforeEach(function () {
    Artisan::call('migrate', ['--force' => true]);
    DB::table('customers')->whereIn('phone_number', RACE_PHONES)->delete();
});

afterEach(function () {
    DB::table('customers')->whereIn('phone_number', RACE_PHONES)->delete();
});

it('creates exactly one row when concurrent calls use the same number in different formats', function () {
    $formats = ['01755555555', '+8801755555555', '8801755555555', '01755555555', '+880 1755-555555', '01755555555'];

    // One closure per line: the closure serializer cannot tell apart two closures on one line.
    $callers = [];
    foreach ($formats as $phone) {
        $callers[] = function () use ($phone) {
            $address = new CustomerAddress('Dhaka', 'Dhaka', AreaUnitType::THANA, 'Gulshan', WardUnitType::WARD, 'Ward 19', 'House 1');

            return app(CustomerService::class)->upsertByPhone('Caller', $phone, null, $address)->id;
        };
    }
    $results = race($callers);

    expect(collect($results)->where('ok', true))->toHaveCount(count($formats))
        ->and(collect($results)->pluck('value')->unique())->toHaveCount(1)
        ->and(DB::table('customers')->where('phone_number', '01755555555')->count())->toBe(1);
})->group('serial');

it('lets exactly one of two concurrent createGuestReference calls win', function () {
    $results = race(array_fill(0, 2, function () {
        $address = new CustomerAddress('Dhaka', 'Dhaka', AreaUnitType::THANA, 'Gulshan', WardUnitType::WARD, 'Ward 19', 'House 1');

        return app(CustomerService::class)->createGuestReference('Caller', '01766666666', null, $address)->id;
    }));

    expect(collect($results)->where('ok', true))->toHaveCount(1)
        ->and(collect($results)->firstWhere('ok', false)['code'])->toBe('CUSTOMER_PHONE_EXISTS')
        ->and(DB::table('customers')->where('phone_number', '01766666666')->count())->toBe(1);
})->group('serial');
