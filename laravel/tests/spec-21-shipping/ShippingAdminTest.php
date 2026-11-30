<?php

use App\Enums\ShippingStrategy;
use App\Exceptions\ValidationFailed;
use App\Models\AuditLog;
use App\Models\ShippingRate;
use App\Models\ShippingZone;
use App\Models\User;
use App\Services\Shipping\ShippingZoneService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\StaffHelpers;

/*
| Spec 21 admin side over the real routes, middleware, Form Requests, service and database (port of the legacy
| shipping.api.test.ts zone, rate and RBAC cases). Tests 5 (rate history), 9 (system.configure on every write), 10
| (one default zone); acceptance 10 (every change audited with before and after) and 11 (a Manager gets 403).
*/

uses(RefreshDatabase::class, StaffHelpers::class);

beforeEach(function () {
    $this->admin = User::factory()->admin()->create(['must_change_password' => false]);
    $this->manager = User::factory()->create(['created_by' => $this->admin->id, 'must_change_password' => false]);
    $this->zone = fn (string $code) => ShippingZone::query()->where('code', $code)->firstOrFail();
});

/** A valid new-zone body: the rate is entered with the zone, as the form sends it. */
function zoneBody(array $override = []): array
{
    return array_merge([
        'code' => 'SYLHET_CITY', 'name' => 'Sylhet city', 'sort_order' => '4',
        'rate' => ['strategy' => 'FLAT', 'flat_amount' => '90.00'],
        'districts' => [['district' => 'Sylhet', 'metro_only' => '1']],
    ], $override);
}

describe('access (test 9, acceptance 11)', function () {
    it('sends a signed-out visitor to the admin login', function () {
        $this->get(route('admin.shipping.index'))->assertRedirect(route('admin.login'));
        $this->post(route('admin.shipping.store'), zoneBody())->assertRedirect(route('admin.login'));
    });

    it('is 403 on every route for a Manager without system.configure, and nothing changes', function () {
        $zone = ($this->zone)('INSIDE_DHAKA');
        $before = [ShippingRate::query()->count(), ShippingZone::query()->count(), AuditLog::query()->count()];
        $as = fn () => $this->asStaff($this->manager);

        $as()->get(route('admin.shipping.index'))->assertForbidden();
        $as()->get(route('admin.shipping.create'))->assertForbidden();
        $as()->get(route('admin.shipping.show', $zone->id))->assertForbidden();
        $as()->post(route('admin.shipping.store'), zoneBody())->assertForbidden();
        $as()->patch(route('admin.shipping.update', $zone->id), ['name' => 'Hacked'])->assertForbidden();
        $as()->post(route('admin.shipping.rates.store', $zone->id), ['strategy' => 'FREE'])->assertForbidden();
        $as()->post(route('admin.shipping.default', $zone->id))->assertForbidden();
        $as()->post(route('admin.shipping.unmatched.assign'), ['district' => 'X', 'zone_id' => $zone->id])->assertForbidden();

        expect([ShippingRate::query()->count(), ShippingZone::query()->count(), AuditLog::query()->count()])->toBe($before)
            ->and($zone->refresh()->name)->toBe('Inside Dhaka');
    });

    it('shows the Shipping link to an Admin and not to a Manager', function () {
        $this->asStaff($this->admin)->get(route('admin.dashboard'))->assertSee(route('admin.shipping.index'));
        $this->asStaff($this->manager)->get(route('admin.dashboard'))->assertDontSee(route('admin.shipping.index'));
    });

    it('has no delete route for a zone, a district or a rate', function () {
        $zone = ($this->zone)('INSIDE_DHAKA');

        $this->asStaff($this->admin)->delete('/admin/settings/shipping/zones/'.$zone->id)->assertStatus(405);
        $this->asStaff($this->admin)->delete('/admin/settings/shipping/zones/'.$zone->id.'/rates')->assertStatus(405);
        expect(ShippingZone::query()->count())->toBe(3);
    });
});

describe('the zone list', function () {
    it('lists every seeded zone with its districts and current rate, and marks the default', function () {
        $this->asStaff($this->admin)->get(route('admin.shipping.index'))->assertOk()
            ->assertSeeInOrder(['Inside Dhaka', 'Flat ৳ 60.00', 'Dhaka Suburbs', 'Flat ৳ 100.00', 'Gazipur', 'Outside Dhaka', 'Default (fallback)', 'Flat ৳ 120.00', 'Used when no district matches.']);
    });

    it('describes each strategy in words', function () {
        $service = app(ShippingZoneService::class);
        $service->createRate($this->admin, ($this->zone)('DHAKA_SUBURB')->id, ['strategy' => 'FREE_OVER_THRESHOLD', 'flat_amount' => '100.00', 'free_over_amount' => '2000.00']);
        $service->createRate($this->admin, ($this->zone)('OUTSIDE_DHAKA')->id, ['strategy' => 'FREE']);

        $this->asStaff($this->admin)->get(route('admin.shipping.index'))->assertSee('Free over ৳ 2,000.00, otherwise ৳ 100.00')->assertSee('Free');
    });
});

describe('rate changes (acceptance 9 and 10, test 5)', function () {
    it('supersedes the rate, applies to the next quote, keeps history and audits before and after', function () {
        $zone = ($this->zone)('INSIDE_DHAKA');

        $this->asStaff($this->admin)->post(route('admin.shipping.rates.store', $zone->id), ['strategy' => 'FLAT', 'flat_amount' => '75'])
            ->assertRedirect()->assertSessionHas('status', fn ($s) => str_contains($s, 'Existing orders are not affected'));

        $this->getJson('/api/shipping/quote?district=Dhaka&areaUnitType=THANA')->assertJsonPath('data.amount', '75.00');
        expect(ShippingRate::query()->where('zone_id', $zone->id)->count())->toBe(2);

        $log = AuditLog::query()->where('action', 'shipping_rate_changed')->latest('id')->first();
        expect($log->actor_user_id)->toBe($this->admin->id)
            ->and($log->previous_value)->toMatchArray(['zone_code' => 'INSIDE_DHAKA', 'strategy' => 'FLAT', 'flat_amount' => '60.00'])
            ->and($log->new_value)->toMatchArray(['zone_code' => 'INSIDE_DHAKA', 'strategy' => 'FLAT', 'flat_amount' => '75.00']);
    });

    it('does not touch an order already placed', function () {
        $zone = ($this->zone)('INSIDE_DHAKA');
        $order = App\Models\Order::factory()->create(['shipping_amount' => '60.00', 'shipping_zone_code' => 'INSIDE_DHAKA']);

        $this->asStaff($this->admin)->post(route('admin.shipping.rates.store', $zone->id), ['strategy' => 'FLAT', 'flat_amount' => '99'])->assertRedirect();

        expect($order->refresh())->shipping_amount->toBe('60.00')->shipping_zone_code->toBe('INSIDE_DHAKA');
    });

    it('stores a FREE rate as zero and a threshold rate with its threshold', function () {
        $zone = ($this->zone)('OUTSIDE_DHAKA');

        $this->asStaff($this->admin)->post(route('admin.shipping.rates.store', $zone->id), ['strategy' => 'FREE'])->assertSessionHasNoErrors();
        expect(ShippingRate::query()->where('zone_id', $zone->id)->latest('created_at')->latest('id')->first())
            ->flat_amount->toBe('0.00')->free_over_amount->toBeNull();

        $this->asStaff($this->admin)->post(route('admin.shipping.rates.store', $zone->id), ['strategy' => 'FREE_OVER_THRESHOLD', 'flat_amount' => '120', 'free_over_amount' => '3000'])->assertSessionHasNoErrors();
        $this->getJson('/api/shipping/quote?district=Sylhet&areaUnitType=UPAZILA')->assertJsonPath('data.freeShippingRemaining', '3000.00');
    });

    it('shows the history newest first and paginated', function () {
        $zone = ($this->zone)('INSIDE_DHAKA');
        $service = app(ShippingZoneService::class);
        foreach (['61', '62', '63'] as $amount) {
            $service->createRate($this->admin, $zone->id, ['strategy' => 'FLAT', 'flat_amount' => $amount]);
            usleep(2000);
        }

        $this->asStaff($this->admin)->get(route('admin.shipping.show', $zone->id).'?pageSize=2')->assertOk()
            ->assertSeeInOrder(['Flat ৳ 63.00', 'Flat ৳ 62.00'])->assertDontSee('Flat ৳ 61.00');
        $this->asStaff($this->admin)->get(route('admin.shipping.show', $zone->id).'?pageSize=2&page=2')->assertSee('Flat ৳ 61.00')->assertSee('Flat ৳ 60.00');
    });

    it('validates the rate: the threshold is all-or-nothing, a charge is needed, amounts are non-negative with 2 decimals', function () {
        $url = route('admin.shipping.rates.store', ($this->zone)('INSIDE_DHAKA')->id);
        $post = fn (array $body) => $this->asStaff($this->admin)->post($url, $body);

        $post(['strategy' => 'FREE_OVER_THRESHOLD', 'flat_amount' => '100'])->assertSessionHasErrors('free_over_amount');
        $post(['strategy' => 'FLAT', 'flat_amount' => '100', 'free_over_amount' => '500'])->assertSessionHasErrors('free_over_amount');
        $post(['strategy' => 'FLAT'])->assertSessionHasErrors('flat_amount');
        $post(['strategy' => 'FREE', 'flat_amount' => '50'])->assertSessionHasErrors('flat_amount');
        $post(['strategy' => 'FLAT', 'flat_amount' => '-5'])->assertSessionHasErrors('flat_amount');
        $post(['strategy' => 'FLAT', 'flat_amount' => '10.555'])->assertSessionHasErrors('flat_amount');
        $post(['strategy' => 'FLAT', 'flat_amount' => 'abc'])->assertSessionHasErrors('flat_amount');
        $post(['strategy' => 'PER_KG', 'flat_amount' => '10'])->assertSessionHasErrors('strategy');
        $post(['strategy' => 'FLAT', 'flat_amount' => '10', 'zone_id' => 'x'])->assertSessionHasErrors('zone_id');

        expect(ShippingRate::query()->count())->toBe(3); // only the seeded rates
    });
});

describe('zones', function () {
    it('creates a zone with its rate and districts in one step, audits it, and prices with it', function () {
        $this->asStaff($this->admin)->post(route('admin.shipping.store'), zoneBody())->assertSessionHasNoErrors()->assertRedirect();

        $zone = ($this->zone)('SYLHET_CITY');
        expect($zone->is_default)->toBeFalse()
            ->and(DB::table('shipping_zone_districts')->where('zone_id', $zone->id)->get(['district', 'metro_only'])->map(fn ($r) => [$r->district, (bool) $r->metro_only])->all())->toBe([['Sylhet', true]]);
        $this->getJson('/api/shipping/quote?district=sylhet&areaUnitType=THANA')->assertJsonPath('data.zoneName', 'Sylhet city')->assertJsonPath('data.amount', '90.00');
        $this->getJson('/api/shipping/quote?district=Sylhet&areaUnitType=UPAZILA')->assertJsonPath('data.zoneName', 'Outside Dhaka'); // metro only

        $log = AuditLog::query()->where('action', 'shipping_zone_created')->first();
        expect($log->entity_id)->toBe($zone->id)->and($log->new_value['rate'])->toMatchArray(['strategy' => 'FLAT', 'flat_amount' => '90.00']);
    });

    it('rejects a duplicate code, a bad code, a duplicate district and a district that belongs to another zone', function () {
        $post = fn (array $body) => $this->asStaff($this->admin)->post(route('admin.shipping.store'), $body);

        $post(zoneBody(['code' => 'INSIDE_DHAKA']))->assertSessionHasErrors('catalogue');
        $post(zoneBody(['code' => 'bad code']))->assertSessionHasErrors('code');
        $post(zoneBody(['districts' => [['district' => 'Sylhet', 'metro_only' => '0'], ['district' => ' sylhet ', 'metro_only' => '0']]]))->assertSessionHasErrors('districts');
        $post(zoneBody(['districts' => [['district' => 'Gazipur', 'metro_only' => '0']]]))->assertSessionHasErrors('catalogue');
        $post(zoneBody(['rate' => ['strategy' => 'FLAT']]))->assertSessionHasErrors('rate.flat_amount');

        expect(ShippingZone::query()->count())->toBe(3);
    });

    it('rejects client-supplied fields that are not part of the form (unknown-field rule)', function () {
        $this->asStaff($this->admin)->post(route('admin.shipping.store'), zoneBody(['is_default' => '1']))->assertSessionHasErrors('is_default');
        $this->asStaff($this->admin)->patch(route('admin.shipping.update', ($this->zone)('INSIDE_DHAKA')->id), ['code' => 'NEW'])->assertSessionHasErrors('code');
    });

    it('replaces a zone\'s district list in full, which also clears a matching unmatched entry', function () {
        DB::table('shipping_unmatched_districts')->insert(['district_key' => 'comilla', 'district_text' => 'Comilla', 'occurrences' => 3]);
        $zone = ($this->zone)('DHAKA_SUBURB');
        $body = ['name' => 'Dhaka outskirts', 'districts' => [
            ['district' => 'Dhaka', 'metro_only' => '0'], ['district' => 'Gazipur', 'metro_only' => '0'], ['district' => 'Comilla', 'metro_only' => '0'], ['district' => '', 'metro_only' => '0'],
        ]];

        $this->asStaff($this->admin)->get(route('admin.shipping.index'))->assertSee('Comilla');
        $this->asStaff($this->admin)->patch(route('admin.shipping.update', $zone->id), $body)->assertSessionHasNoErrors();

        // Narayanganj is gone (it was not in the list); Comilla is in.
        $this->getJson('/api/shipping/quote?district=Narayanganj&areaUnitType=UPAZILA')->assertJsonPath('data.zoneName', 'Outside Dhaka');
        $this->getJson('/api/shipping/quote?district=Comilla&areaUnitType=UPAZILA')->assertJsonPath('data.zoneName', 'Dhaka outskirts');
        $this->asStaff($this->admin)->get(route('admin.shipping.index'))->assertDontSee('data-testid="unmatched-row"', false);

        $log = AuditLog::query()->where('action', 'shipping_zone_updated')->first();
        expect(collect($log->previous_value['districts'])->pluck('district')->all())->toContain('Narayanganj')
            ->and(collect($log->new_value['districts'])->pluck('district')->all())->not->toContain('Narayanganj')->toContain('Comilla');
    });

    it('lists unmatched districts and assigns one to a zone from the list', function () {
        DB::table('shipping_unmatched_districts')->insert(['district_key' => 'comilla', 'district_text' => 'Comilla', 'occurrences' => 3]);
        $this->asStaff($this->admin)->get(route('admin.shipping.index'))->assertSee('data-testid="unmatched-row"', false)->assertSee('Comilla');

        $this->asStaff($this->admin)->post(route('admin.shipping.unmatched.assign'), ['district' => 'Comilla', 'zone_id' => ($this->zone)('DHAKA_SUBURB')->id, 'metro_only' => '0'])
            ->assertSessionHasNoErrors();

        $this->getJson('/api/shipping/quote?district=Comilla&areaUnitType=UPAZILA')->assertJsonPath('data.amount', '100.00');
        $this->asStaff($this->admin)->get(route('admin.shipping.index'))->assertSee('No unmatched districts.');
        expect(DB::table('shipping_zone_districts')->where('zone_id', ($this->zone)('DHAKA_SUBURB')->id)->count())->toBe(4); // the three seeded, plus one
    });

    it('swaps the default zone in one step and keeps exactly one default (test 10)', function () {
        $target = ($this->zone)('DHAKA_SUBURB');

        $this->asStaff($this->admin)->post(route('admin.shipping.default', $target->id))->assertSessionHasNoErrors();

        expect(ShippingZone::query()->where('is_default', true)->pluck('code')->all())->toBe(['DHAKA_SUBURB']);
        $log = AuditLog::query()->where('action', 'shipping_default_zone_changed')->first();
        expect($log->previous_value)->toBe(['code' => 'OUTSIDE_DHAKA'])->and($log->new_value)->toBe(['code' => 'DHAKA_SUBURB']);
        // Sylhet now falls to the new default, and is tallied for review at order time (not here).
        $this->getJson('/api/shipping/quote?district=Sylhet&areaUnitType=UPAZILA')->assertJsonPath('data.zoneName', 'Dhaka Suburbs');
    });

    it('refuses to make a zone without a rate the default', function () {
        $service = app(ShippingZoneService::class);
        $bare = $service->createZone($this->admin, ['code' => 'BARE', 'name' => 'Bare']);

        expect(fn () => $service->makeDefault($this->admin, $bare->id))->toThrow(ValidationFailed::class, 'Set a rate before making this zone the default.');
        expect(ShippingZone::query()->where('is_default', true)->pluck('code')->all())->toBe(['OUTSIDE_DHAKA']);
    });

    it('answers 404 for an unknown zone', function () {
        $missing = (string) Illuminate\Support\Str::uuid();

        $this->asStaff($this->admin)->get(route('admin.shipping.show', $missing))->assertNotFound();
        $this->asStaff($this->admin)->post(route('admin.shipping.rates.store', $missing), ['strategy' => 'FREE'])->assertNotFound();
        $this->asStaff($this->admin)->post(route('admin.shipping.default', $missing))->assertNotFound();
    });

    it('renders the create and edit forms', function () {
        $this->asStaff($this->admin)->get(route('admin.shipping.create'))->assertOk()->assertSee('Add shipping zone')->assertSee('name="rate[strategy]"', false);
        $this->asStaff($this->admin)->get(route('admin.shipping.show', ($this->zone)('DHAKA_SUBURB')->id))->assertOk()
            ->assertSee('This changes what customers are charged from now on. Existing orders are not affected.')
            ->assertSee('value="Gazipur"', false)->assertSee('Make default');
        $this->asStaff($this->admin)->get(route('admin.shipping.show', ($this->zone)('OUTSIDE_DHAKA')->id))->assertOk()->assertDontSee('Make default')->assertSee('Default (fallback)');
    });
});

it('keeps the supersede-never-mutate rule: the model has no update path for a rate', function () {
    $rate = ShippingRate::query()->first();

    expect($rate::UPDATED_AT)->toBeNull()->and($rate->strategy)->toBeInstanceOf(ShippingStrategy::class);
});
