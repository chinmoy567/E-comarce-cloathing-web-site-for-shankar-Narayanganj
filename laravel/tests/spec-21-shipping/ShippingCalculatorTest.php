<?php

use App\Enums\ShippingStrategy;
use App\Exceptions\ServiceUnavailable;
use App\Models\ShippingRate;
use App\Models\ShippingZone;
use App\Services\Shipping\ShippingCalculator;
use App\Services\Shipping\ShippingInput;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Tests\Support\RawSql;

/*
| Spec 21 computeShipping() against the real seeded zone and rate tables (port of the legacy
| spec-21-shipping/computeShipping.unit.test.ts). Tests required: 1 (zone resolution), 2 (strategies and the exact
| threshold boundary), 7 (determinism), 10 (a second default zone is structurally impossible), plus the append-only
| rate history, the unmatched-district tally and the schema CHECKs.
*/

uses(RefreshDatabase::class);

/** A "now" safely after every rate a test inserts. */
function later(): CarbonImmutable
{
    return CarbonImmutable::now()->addMinute();
}

function quote(string $district, bool $metro, string $subtotal = '1000.00', bool $record = false)
{
    return app(ShippingCalculator::class)->computeShipping(new ShippingInput($district, $metro, $subtotal, later(), $record));
}

/** Supersede a zone's rate, as the admin screen does: a newer row, never an update. */
function setRate(string $zoneCode, ShippingStrategy $strategy, string $flat, ?string $freeOver = null, ?CarbonImmutable $from = null): void
{
    ShippingRate::query()->create([
        'zone_id' => ShippingZone::query()->where('code', $zoneCode)->value('id'),
        'strategy' => $strategy,
        'flat_amount' => $flat,
        'free_over_amount' => $freeOver,
        'effective_from' => $from ?? CarbonImmutable::now()->addSecond(),
    ]);
}

describe('zone resolution (test 1)', function () {
    it('charges the INSIDE_DHAKA rate to a metropolitan Dhaka address', function () {
        $q = quote('Dhaka', true);

        expect($q->zoneCode)->toBe('INSIDE_DHAKA')->and($q->amount)->toBe('60.00')->and($q->freeShippingApplied)->toBeFalse();
    });

    it('charges the DHAKA_SUBURB rate to the same district when it is not metropolitan', function () {
        expect(quote('Dhaka', false))->toMatchObject(['zoneCode' => 'DHAKA_SUBURB', 'amount' => '100.00']);
    });

    it('falls from the metro rule to the non-metro rule for a district with only a non-metro mapping', function () {
        expect(quote('Gazipur', true))->toMatchObject(['zoneCode' => 'DHAKA_SUBURB', 'amount' => '100.00']);
        expect(quote('Narayanganj', false))->toMatchObject(['zoneCode' => 'DHAKA_SUBURB', 'amount' => '100.00']);
    });

    it('matches the district case-insensitively and ignores surrounding whitespace', function () {
        expect(quote('  dHaKa ', true)->zoneCode)->toBe('INSIDE_DHAKA');
        expect(quote('GAZIPUR', false)->zoneCode)->toBe('DHAKA_SUBURB');
    });

    it('resolves an unmapped district to the default zone: never an error, never zero (acceptance 2)', function () {
        $q = quote('Sylhet', false);

        expect($q)->toMatchObject(['zoneCode' => 'OUTSIDE_DHAKA', 'amount' => '120.00']);
        expect((float) $q->amount)->toBeGreaterThan(0);
    });
});

describe('strategies (test 2)', function () {
    it('FLAT returns the flat amount whatever the subtotal', function () {
        expect(quote('Sylhet', false, '1.00')->amount)->toBe('120.00');
        expect(quote('Sylhet', false, '1000000.00')->amount)->toBe('120.00');
    });

    it('FREE returns 0 and flags free shipping', function () {
        setRate('OUTSIDE_DHAKA', ShippingStrategy::FREE, '0.00');

        expect(quote('Sylhet', false))->toMatchObject(['amount' => '0.00', 'freeShippingApplied' => true, 'freeShippingRemaining' => null]);
    });

    it('FREE_OVER_THRESHOLD ships free at exactly the threshold and charges the flat amount one taka below (acceptance 8)', function () {
        setRate('OUTSIDE_DHAKA', ShippingStrategy::FREE_OVER_THRESHOLD, '120.00', '2000.00');

        expect(quote('Sylhet', false, '2000.00'))->toMatchObject(['amount' => '0.00', 'freeShippingApplied' => true, 'freeShippingRemaining' => null]);
        expect(quote('Sylhet', false, '2000.01')->amount)->toBe('0.00');
        expect(quote('Sylhet', false, '1999.00'))->toMatchObject(['amount' => '120.00', 'freeShippingApplied' => false, 'freeShippingRemaining' => '1.00']);
        expect(quote('Sylhet', false, '500.00')->freeShippingRemaining)->toBe('1500.00');
    });

    it('does exact whole-paisa arithmetic', function () {
        setRate('OUTSIDE_DHAKA', ShippingStrategy::FREE_OVER_THRESHOLD, '120.10', '1000.10');

        $q = quote('Sylhet', false, '999.99');

        expect($q->amount)->toBe('120.10')->and($q->freeShippingRemaining)->toBe('0.11');
    });
});

describe('rate history', function () {
    it('uses the newest rate whose effective_from has passed and ignores a future-dated one', function () {
        setRate('INSIDE_DHAKA', ShippingStrategy::FLAT, '75.00');
        expect(quote('Dhaka', true)->amount)->toBe('75.00');

        setRate('INSIDE_DHAKA', ShippingStrategy::FLAT, '999.00', null, CarbonImmutable::now()->addDay());
        expect(quote('Dhaka', true)->amount)->toBe('75.00');

        // Earlier rows are kept (append-only), not overwritten.
        $zone = ShippingZone::query()->where('code', 'INSIDE_DHAKA')->value('id');
        expect(ShippingRate::query()->where('zone_id', $zone)->count())->toBe(3);
    });
});

it('is deterministic: two calls in one transaction agree (test 7)', function () {
    $input = new ShippingInput('Dhaka', true, '1234.56', later());
    $calc = app(ShippingCalculator::class);

    $both = DB::transaction(fn () => [$calc->computeShipping($input), $calc->computeShipping($input)]);

    expect($both[0])->toEqual($both[1]);
});

it('fails with a clear 503 rather than charging nothing when the default zone has no rate', function () {
    ShippingRate::query()->where('zone_id', ShippingZone::query()->where('is_default', true)->value('id'))->delete();

    expect(fn () => quote('Sylhet', false))->toThrow(ServiceUnavailable::class, 'Delivery charge is not configured.');
});

describe('unmatched districts', function () {
    it('does not tally a district when recordUnmatched is off (public advisory paths)', function () {
        quote('Atlantis', false, '100.00', false);

        expect(DB::table('shipping_unmatched_districts')->count())->toBe(0);
    });

    it('tallies it at order time, counts repeats, logs it, and clears once a mapping exists', function () {
        Log::spy();
        quote('Atlantis', false, '100.00', true);
        quote(' atlantis ', false, '100.00', true);

        Log::shouldHaveReceived('warning')->with('shipping.zone_unmatched', Mockery::any())->twice();
        $row = DB::table('shipping_unmatched_districts')->first();
        expect(DB::table('shipping_unmatched_districts')->count())->toBe(1)
            ->and($row->district_text)->toBe('Atlantis')->and($row->occurrences)->toBe(2);

        DB::table('shipping_zone_districts')->insert(['zone_id' => ShippingZone::query()->where('is_default', true)->value('id'), 'district' => 'Atlantis', 'metro_only' => false]);

        // Mapped now: it resolves as matched, so no further tally.
        quote('Atlantis', false, '100.00', true);
        expect(DB::table('shipping_unmatched_districts')->value('occurrences'))->toBe(2);
    });

    it('bounds the tally key so a huge guest district cannot bloat the table', function () {
        quote(str_repeat('x', 5000), false, '100.00', true);

        $row = DB::table('shipping_unmatched_districts')->first();
        expect(strlen($row->district_key))->toBeLessThanOrEqual(120)->and(strlen($row->district_text))->toBeLessThanOrEqual(150);
    });
});

describe('schema guarantees (test 10)', function () {
    it('a second default zone cannot exist', function () {
        RawSql::assertRejected(
            fn () => DB::table('shipping_zones')->insert(['id' => (string) Str::uuid(), 'code' => 'SECOND_DEFAULT', 'name' => 'Second', 'is_default' => true]),
            RawSql::DUPLICATE_KEY, 'shipping_zones_single_default_key',
        );
    });

    it('rejects a threshold on a non-threshold strategy and a missing threshold', function () {
        $zone = ShippingZone::query()->where('code', 'INSIDE_DHAKA')->value('id');

        RawSql::assertRejected(fn () => DB::table('shipping_rates')->insert(['id' => (string) Str::uuid(), 'zone_id' => $zone, 'strategy' => 'FLAT', 'flat_amount' => 10, 'free_over_amount' => 500]), RawSql::CHECK_VIOLATION, 'shipping_rates_threshold_check');
        RawSql::assertRejected(fn () => DB::table('shipping_rates')->insert(['id' => (string) Str::uuid(), 'zone_id' => $zone, 'strategy' => 'FREE_OVER_THRESHOLD', 'flat_amount' => 10]), RawSql::CHECK_VIOLATION, 'shipping_rates_threshold_check');
    });

    it('rejects a negative amount and an unknown strategy', function () {
        $zone = ShippingZone::query()->where('code', 'INSIDE_DHAKA')->value('id');

        RawSql::assertRejected(fn () => DB::table('shipping_rates')->insert(['id' => (string) Str::uuid(), 'zone_id' => $zone, 'strategy' => 'FLAT', 'flat_amount' => -1]), RawSql::CHECK_VIOLATION, 'shipping_rates_flat_amount_check');
        RawSql::assertRejected(fn () => DB::table('shipping_rates')->insert(['id' => (string) Str::uuid(), 'zone_id' => $zone, 'strategy' => 'PER_KG', 'flat_amount' => 10]), RawSql::CHECK_VIOLATION, 'shipping_rates_strategy_check');
    });

    it('maps one district to one zone per metro flag, case-insensitively', function () {
        RawSql::assertRejected(
            fn () => DB::table('shipping_zone_districts')->insert(['zone_id' => ShippingZone::query()->where('code', 'DHAKA_SUBURB')->value('id'), 'district' => 'DHAKA', 'metro_only' => true]),
            RawSql::DUPLICATE_KEY, 'shipping_zone_districts_district_metro_key',
        );
    });
});
