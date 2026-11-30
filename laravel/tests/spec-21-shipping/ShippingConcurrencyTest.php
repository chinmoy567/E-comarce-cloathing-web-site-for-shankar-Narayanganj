<?php

use App\Models\ShippingRate;
use App\Models\ShippingZone;
use App\Models\User;
use App\Services\Shipping\ShippingCalculator;
use App\Services\Shipping\ShippingInput;
use App\Services\Shipping\ShippingZoneService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

use function Tests\Support\race;

require_once __DIR__.'/../Support/race.php';

/*
| Spec 21 tests 8 and 10 with real concurrency: several PHP processes, each with its own MySQL connection, change the
| default zone and the rate table at the same moment. No RefreshDatabase (the workers cannot see its open transaction),
| so this file removes what it created.
*/

/** A closure for race(): one admin making a zone the default. It captures only ids. */
function defaultSwapper(string $actorId, string $zoneId): Closure
{
    return function () use ($actorId, $zoneId) {
        app(ShippingZoneService::class)->makeDefault(User::query()->findOrFail($actorId), $zoneId);

        return 'ok';
    };
}

beforeEach(function () {
    Artisan::call('migrate', ['--force' => true]);
    $this->originalDefault = ShippingZone::query()->where('is_default', true)->value('id');
    $this->admin = User::factory()->admin()->create(['must_change_password' => false]);
    $this->zoneIds = collect(['RACE_A', 'RACE_B', 'RACE_C'])->map(function ($code) {
        $zone = app(ShippingZoneService::class)->createZone($this->admin, ['code' => $code, 'name' => $code, 'rate' => ['strategy' => 'FLAT', 'flat_amount' => '50.00']]);

        return $zone->id;
    });
});

afterEach(function () {
    DB::table('shipping_zones')->update(['is_default' => false]);
    DB::table('shipping_zones')->where('id', $this->originalDefault)->update(['is_default' => true]);
    DB::table('shipping_rates')->whereIn('zone_id', $this->zoneIds)->delete();
    DB::table('shipping_zones')->whereIn('id', $this->zoneIds)->delete();
    DB::table('shipping_rates')->where('zone_id', $this->originalDefault)->where('flat_amount', '777.00')->delete();
    $this->admin->delete();
});

it('keeps exactly one default zone when several admins swap it at once (test 10)', function () {
    $actor = $this->admin->id;
    $closures = $this->zoneIds->map(fn ($zoneId) => defaultSwapper($actor, $zoneId))->all();

    $results = collect(race($closures));

    expect($results->pluck('value')->unique()->all())->toBe(['ok']) // none fails on the single-default unique key
        ->and(DB::table('shipping_zones')->where('is_default', true)->count())->toBe(1)
        ->and($this->zoneIds->contains(DB::table('shipping_zones')->where('is_default', true)->value('id')))->toBeTrue();
});

it('never prices a checkout with a half-written rate while rates are inserted (test 8)', function () {
    $default = $this->originalDefault;
    $actor = $this->admin->id;
    $writer = function () use ($default, $actor) {
        app(ShippingZoneService::class)->createRate(User::query()->findOrFail($actor), $default, ['strategy' => 'FLAT', 'flat_amount' => '777.00']);

        return 'written';
    };
    $reader = function () {
        $quote = app(ShippingCalculator::class)->computeShipping(new ShippingInput('Sylhet', false, '1000.00', CarbonImmutable::now()));

        // Either the old rate or the new one, never zero and never an error.
        return in_array($quote->amount, ['120.00', '777.00'], true) ? 'priced' : 'bad:'.$quote->amount;
    };

    $results = collect(race([$writer, $reader, $reader, $reader]))->pluck('value');

    expect($results->all())->toBe(['written', 'priced', 'priced', 'priced']);
    expect(ShippingRate::query()->where('zone_id', $default)->where('flat_amount', '777.00')->count())->toBe(1);
});
