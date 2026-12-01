<?php

use App\Enums\AreaUnitType;
use App\Enums\WardUnitType;
use App\Models\Customer;
use App\Models\GeoDistrict;
use App\Models\GeoDivision;
use App\Models\User;
use App\Services\Customers\ProfileCompleteness;
use Illuminate\Foundation\Testing\RefreshDatabase;

/*
| Spec 08 acceptance 14-16, tests 13-14 (02-customer §2.2/§2.3): the completeness evaluator spec 11
| calls, and the profile and address pages.
*/

uses(RefreshDatabase::class);

function fullCustomer(): Customer
{
    return Customer::factory()->registered()->create([
        'full_name' => 'Amina Begum', 'division' => 'Dhaka', 'district' => 'Dhaka',
        'area_unit_type' => 'THANA', 'area_unit_name' => 'Gulshan', 'ward_unit_type' => 'WARD', 'ward_unit_name' => 'Ward 19',
        'detailed_address' => 'House 1, Road 2', 'email' => null, 'postal_code' => null,
    ]);
}

describe('ProfileCompleteness', function () {
    it('is complete with every required field, without email or postal code (acceptance 15)', function () {
        expect(ProfileCompleteness::evaluate(fullCustomer()))->toBe(['complete' => true, 'missingFields' => []]);
    });

    it('names each required field when it alone is missing (test 13)', function (string $column, string $name) {
        $customer = fullCustomer();
        $customer->forceFill([$column => ''])->save();

        expect(ProfileCompleteness::evaluate($customer->fresh()))->toBe(['complete' => false, 'missingFields' => [$name]]);
    })->with([
        ['full_name', 'fullName'],
        ['division', 'division'],
        ['district', 'district'],
        ['area_unit_name', 'areaUnit'],
        ['ward_unit_name', 'wardUnit'],
        ['detailed_address', 'detailedAddress'],
    ]);

    it('lists everything for a fresh account and never email or postal code (acceptance 14)', function () {
        $fresh = Customer::factory()->registered()->create([
            'full_name' => '', 'division' => '', 'district' => '', 'area_unit_name' => '', 'ward_unit_name' => '', 'detailed_address' => '',
        ]);

        expect(ProfileCompleteness::evaluate($fresh)['missingFields'])->toBe(['fullName', 'division', 'district', 'areaUnit', 'wardUnit', 'detailedAddress']);
    });
});

describe('profile pages', function () {
    beforeEach(function () {
        (new Database\Seeders\GeographySeeder)->run();
        $this->customer = fullCustomer();
        $this->user = User::query()->forceCreate([
            'id' => (string) Illuminate\Support\Str::uuid(), 'role' => 'CUSTOMER', 'phone_number' => $this->customer->phone_number,
            'password_hash' => 'x', 'customer_id' => $this->customer->id,
        ]);
        $this->actingAs($this->user, 'customer');
        $this->division = GeoDivision::query()->where('name', 'Dhaka')->firstOrFail();
        $this->district = GeoDistrict::query()->where('division_id', $this->division->id)->firstOrFail();
    });

    it('shows the missing-fields banner from the server evaluator', function () {
        $this->customer->forceFill(['detailed_address' => ''])->save();

        $this->get('/account/profile')->assertOk()->assertSee('Still needed')->assertSee('Detailed address');
        $this->getJson('/account/me')->assertJsonPath('data.profileComplete', false)->assertJsonPath('data.missingFields', ['detailedAddress']);
    });

    it('saves the address with both discriminators intact (acceptance 16, test 14)', function () {
        $this->put('/account/addresses', [
            'division' => $this->division->name, 'district' => $this->district->name,
            'area_unit_type' => 'UPAZILA', 'area_unit_name' => 'Savar', 'ward_unit_type' => 'UNION', 'ward_unit_name' => 'Aminbazar',
            'detailed_address' => 'Village road 5', 'postal_code' => '',
        ])->assertRedirect();

        $fresh = $this->customer->fresh();
        expect($fresh->area_unit_type)->toBe(AreaUnitType::UPAZILA)
            ->and($fresh->ward_unit_type)->toBe(WardUnitType::UNION)
            ->and($fresh->area_unit_name)->toBe('Savar')
            ->and($fresh->postal_code)->toBeNull();

        $this->put('/account/addresses', [
            'division' => $this->division->name, 'district' => $this->district->name,
            'area_unit_type' => 'THANA', 'area_unit_name' => 'Gulshan', 'ward_unit_type' => 'WARD', 'ward_unit_name' => 'Ward 19',
            'detailed_address' => 'House 1',
        ]);
        expect($this->customer->fresh()->area_unit_type)->toBe(AreaUnitType::THANA)
            ->and($this->customer->fresh()->ward_unit_type)->toBe(WardUnitType::WARD);
    });

    it('rejects a district from another division and an unknown division', function () {
        $other = GeoDivision::query()->where('id', '!=', $this->division->id)->firstOrFail();
        $base = ['area_unit_type' => 'THANA', 'area_unit_name' => 'X', 'ward_unit_type' => 'WARD', 'ward_unit_name' => 'Y', 'detailed_address' => 'Z'];

        $this->put('/account/addresses', $base + ['division' => $other->name, 'district' => $this->district->name])->assertSessionHasErrors('district');
        $this->put('/account/addresses', $base + ['division' => 'Atlantis', 'district' => 'Nowhere'])->assertSessionHasErrors('division');
    });

    it('saves the name, and only for the signed-in customer', function () {
        $other = fullCustomer();

        $this->patch('/account/profile', ['full_name' => 'Amina B.', 'customer_id' => $other->id])->assertSessionHasErrors();
        $this->patch('/account/profile', ['full_name' => 'Amina B.'])->assertRedirect();

        expect($this->customer->fresh()->full_name)->toBe('Amina B.')->and($other->fresh()->full_name)->toBe('Amina Begum');
    });

    it('renders every account page', function (string $path) {
        $this->get($path)->assertOk();
    })->with(['/account', '/account/profile', '/account/change-password', '/account/phone', '/account/email', '/account/orders']);
});
describe('old Next.js URLs (spec 23 acceptance 1)', function () {
    it('sends the old ?token= confirmation link to the current verify route, and anything malformed to the account page', function () {
        $token = str_repeat('a', 48);

        $this->get('/account/verify-email?token='.$token)->assertRedirect(route('account.email.verify', ['token' => $token]));
        $this->get('/account/verify-email?token=bad')->assertRedirect(route('account.home'));
        $this->get('/account/verify-email')->assertRedirect(route('account.home'));
    });

    it('sends the old /account/addresses page to the profile page for a signed-in customer and to sign-in otherwise', function () {
        $this->get('/account/addresses')->assertRedirect(route('auth.login'));

        $this->actingAs(App\Models\User::factory()->customer()->create(), 'customer')->get('/account/addresses')->assertRedirect(route('account.profile'));
    });
});
