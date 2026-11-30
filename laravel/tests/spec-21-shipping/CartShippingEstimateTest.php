<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\CartHelpers;
use Tests\Support\StorefrontHelpers;

/*
| Spec 21 frontend rules on the cart page: shipping reads "Calculated at checkout" until the visitor chooses a
| district, no number is shown or guessed before that, and the choice list comes from the server. The estimate
| itself is the POST /api/checkout/validate answer (ShippingEndpointsTest); Alpine only displays it.
*/

uses(RefreshDatabase::class, StorefrontHelpers::class, CartHelpers::class);

beforeEach(function () {
    $this->resetStorefrontState();
    $this->variant = $this->makeProduct(['base_price' => '1250.00'], 20)->variants->first();
    $this->cookie = $this->newGuest();
    $this->addTo($this->cookie, $this->variant->id, 2);
});

/** Two divisions, three districts, one name in both divisions. */
function seedDistricts(): void
{
    foreach ([['BD10', 'Chattogram'], ['BD20', 'Sylhet']] as [$pcode, $name]) {
        DB::table('geo_divisions')->insert(['id' => (string) Str::uuid(), 'pcode' => $pcode, 'name' => $name]);
    }
    $divisions = DB::table('geo_divisions')->pluck('id', 'name');
    foreach ([['BD1001', 'Coxs Bazar', 'Chattogram'], ['BD1002', 'Twin', 'Chattogram'], ['BD2001', 'Twin', 'Sylhet']] as [$pcode, $name, $division]) {
        DB::table('geo_districts')->insert(['id' => (string) Str::uuid(), 'pcode' => $pcode, 'name' => $name, 'division_id' => $divisions[$division]]);
    }
}

it('says "Calculated at checkout" and shows no amount before a district is chosen', function () {
    $html = $this->asGuest($this->cookie)->get('/cart')->assertOk()->getContent();

    expect($html)->toContain('data-testid="shipping-estimate"')->toContain('Calculated at checkout')
        ->and($html)->not->toContain('৳ 60.00')->not->toContain('৳ 100.00')->not->toContain('৳ 120.00');
});

it('offers the districts from the server, once each, and no preselected area type', function () {
    seedDistricts();

    $html = $this->asGuest($this->cookie)->get('/cart')->assertOk()->getContent();
    preg_match_all('#<option value="([^"]+)">([^<]+)</option>#', $html, $m);
    $names = array_values(array_filter($m[1], fn ($v) => ! in_array($v, ['THANA', 'UPAZILA'], true)));

    expect($names)->toContain('Twin')->and(array_count_values($names)['Twin'])->toBe(1)
        ->and($names)->toContain('Coxs Bazar')
        ->and($html)->toContain('<option value="THANA">')->toContain('<option value="UPAZILA">')
        ->and($html)->not->toMatch('/<option value="(THANA|UPAZILA)" selected/');
});
