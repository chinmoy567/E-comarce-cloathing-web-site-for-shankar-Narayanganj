<?php

use App\Enums\CouponStatus;
use App\Models\AuditLog;
use App\Models\Coupon;
use App\Models\CouponUsage;
use App\Models\Customer;
use App\Models\Order;
use App\Models\User;
use App\Services\Auth\PermissionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\StaffHelpers;

/*
| Spec 10 admin side over the real routes, middleware, Form Requests, service and database (port of the legacy
| spec-10-coupon/coupons.api.test.ts): the permission matrix (06-rbac §5.18, tests 20), create/update rules (§8.4), the
| status route, delete vs archive (§8.9), the derived Expired label, usage view, audit rows (test 21) and pagination.
*/

uses(RefreshDatabase::class, StaffHelpers::class);

beforeEach(function () {
    $this->admin = User::factory()->admin()->create(['must_change_password' => false]);
    $this->manager = User::factory()->create(['created_by' => $this->admin->id, 'must_change_password' => false]);
});

/** A valid form body. Times are typed in Asia/Dhaka, as the form sends them. */
function couponForm(array $override = []): array
{
    return array_merge([
        'code' => 'SAVE20', 'name' => 'Eid sale', 'discount_type' => 'PERCENTAGE', 'discount_value' => '20',
        'starts_at' => '2026-12-01T09:00', 'expires_at' => '2027-12-31T23:59', 'customer_eligibility' => 'ALL_CUSTOMERS',
    ], $override);
}

function grant(object $test, string ...$keys): void
{
    foreach ($keys as $key) {
        app(PermissionService::class)->grant($test->manager->id, $key, $test->admin->id);
    }
}

describe('permission matrix (§5.18, §8.19, test 20)', function () {
    it('redirects a signed-out visitor to the admin login', function () {
        $this->get(route('admin.coupons.index'))->assertRedirect(route('admin.login'));
        $this->post(route('admin.coupons.store'), couponForm())->assertRedirect(route('admin.login'));
    });

    it('coupon.view and coupon.usage.view are Yes for a Manager: list, detail and usage open', function () {
        $coupon = Coupon::factory()->create();

        $this->asStaff($this->manager)->get(route('admin.coupons.index'))->assertOk();
        $this->asStaff($this->manager)->get(route('admin.coupons.show', $coupon->id))->assertOk();
        $this->asStaff($this->manager)->get(route('admin.coupons.usages', $coupon->id))->assertOk();
    });

    it('coupon.create is Assigned: 403 and nothing stored until it is granted, and the list still works (acceptance 20)', function () {
        $this->asStaff($this->manager)->get(route('admin.coupons.create'))->assertForbidden();
        $this->asStaff($this->manager)->post(route('admin.coupons.store'), couponForm())->assertForbidden();
        $this->asStaff($this->manager)->get(route('admin.coupons.index'))->assertOk();
        expect(Coupon::query()->count())->toBe(0);

        grant($this, 'coupon.create');
        $this->asStaff($this->manager)->get(route('admin.coupons.create'))->assertOk();
        $this->asStaff($this->manager)->post(route('admin.coupons.store'), couponForm())->assertRedirect();
        expect(Coupon::query()->count())->toBe(1);
    });

    it('granting coupon.create flips only create, not update, status or delete', function () {
        $coupon = Coupon::factory()->create();
        grant($this, 'coupon.create');

        $staff = $this->asStaff($this->manager);
        $staff->patch(route('admin.coupons.update', $coupon->id), couponForm())->assertForbidden();
        $staff->post(route('admin.coupons.status', $coupon->id), ['status' => 'DISABLED'])->assertForbidden();
        $staff->delete(route('admin.coupons.destroy', $coupon->id))->assertForbidden();
    });

    it('coupon.update without coupon.status can edit but not change the live status (acceptance 21)', function () {
        $coupon = Coupon::factory()->create(['code' => 'EDIT1', 'name' => 'Old']);
        grant($this, 'coupon.update');

        $this->asStaff($this->manager)->patch(route('admin.coupons.update', $coupon->id), couponForm(['code' => 'EDIT1', 'name' => 'New']))->assertRedirect();
        $this->asStaff($this->manager)->post(route('admin.coupons.status', $coupon->id), ['status' => 'DISABLED'])->assertForbidden();

        expect($coupon->refresh()->name)->toBe('New')->and($coupon->status)->toBe(CouponStatus::ACTIVE);
    });

    it('coupon.status is separate: granted, it can activate and deactivate', function () {
        $coupon = Coupon::factory()->create(['status' => CouponStatus::DRAFT]);
        grant($this, 'coupon.status');

        $this->asStaff($this->manager)->post(route('admin.coupons.status', $coupon->id), ['status' => 'ACTIVE'])->assertRedirect();
        expect($coupon->refresh()->status)->toBe(CouponStatus::ACTIVE);
        $this->asStaff($this->manager)->post(route('admin.coupons.status', $coupon->id), ['status' => 'DISABLED'])->assertRedirect();
        expect($coupon->refresh()->status)->toBe(CouponStatus::DISABLED);
    });

    it('coupon.delete is Assigned: refused until granted', function () {
        $coupon = Coupon::factory()->create();

        $this->asStaff($this->manager)->delete(route('admin.coupons.destroy', $coupon->id))->assertForbidden();
        expect(Coupon::query()->whereKey($coupon->id)->exists())->toBeTrue();

        grant($this, 'coupon.delete');
        $this->asStaff($this->manager)->delete(route('admin.coupons.destroy', $coupon->id))->assertRedirect(route('admin.coupons.index'));
        expect(Coupon::query()->whereKey($coupon->id)->exists())->toBeFalse();
    });

    it('a revoked coupon.usage.view or coupon.view is refused', function () {
        $coupon = Coupon::factory()->create();
        Illuminate\Support\Facades\Gate::define('coupon.usage.view', fn () => false);
        $this->asStaff($this->manager)->get(route('admin.coupons.usages', $coupon->id))->assertForbidden();

        Illuminate\Support\Facades\Gate::define('coupon.view', fn () => false);
        $this->asStaff($this->manager)->get(route('admin.coupons.index'))->assertForbidden();
    });

    it('lets an Admin do everything', function () {
        $this->asStaff($this->admin)->post(route('admin.coupons.store'), couponForm())->assertRedirect();
        $coupon = Coupon::query()->firstOrFail();
        $this->asStaff($this->admin)->post(route('admin.coupons.status', $coupon->id), ['status' => 'ACTIVE'])->assertRedirect();
        $this->asStaff($this->admin)->delete(route('admin.coupons.destroy', $coupon->id))->assertRedirect();
    });

    it('shows the Coupons link only to staff who may open it', function () {
        $this->asStaff($this->manager)->get(route('admin.dashboard'))->assertSee(route('admin.coupons.index'), false);

        Illuminate\Support\Facades\Gate::define('coupon.view', fn () => false);
        $this->asStaff($this->manager)->get(route('admin.dashboard'))->assertDontSee(route('admin.coupons.index'), false);
    });
});

describe('creating a coupon (§8.3, §8.4)', function () {
    it('stores " save20 " as SAVE20, as a draft, with Dhaka times saved in UTC (acceptance 1)', function () {
        $this->asStaff($this->admin)->post(route('admin.coupons.store'), couponForm(['code' => ' save20 ']))->assertRedirect();

        $coupon = Coupon::query()->firstOrFail();
        expect($coupon->code)->toBe('SAVE20')->and($coupon->code_normalized)->toBe('SAVE20')
            ->and($coupon->status)->toBe(CouponStatus::DRAFT)
            ->and($coupon->starts_at->format('Y-m-d H:i'))->toBe('2026-12-01 03:00')   // 09:00 in Dhaka (UTC+6)
            ->and($coupon->expires_at->format('Y-m-d H:i'))->toBe('2027-12-31 17:59')
            ->and($coupon->created_by)->toBe($this->admin->id)->and($coupon->updated_by)->toBe($this->admin->id)
            ->and($coupon->usage_count)->toBe(0);
    });

    it('refuses a second coupon whose code only differs in case or spaces: 409 COUPON_CODE_EXISTS (acceptance 1)', function () {
        $this->asStaff($this->admin)->post(route('admin.coupons.store'), couponForm())->assertRedirect();

        $this->asStaff($this->admin)->post(route('admin.coupons.store'), couponForm(['code' => 'Save20 ']))->assertSessionHasErrors('code');
        expect(Coupon::query()->count())->toBe(1);

        // The service reports it as the 409 the API contract names.
        expect(fn () => app(App\Services\Coupons\CouponService::class)->create($this->admin, ['code' => 'save20', 'name' => 'x', 'discount_type' => 'PERCENTAGE',
            'discount_value' => '5', 'starts_at' => now(), 'expires_at' => now()->addDay(), 'customer_eligibility' => 'ALL_CUSTOMERS']))
            ->toThrow(fn (App\Exceptions\Conflict $e) => $e->clientCode() === 'COUPON_CODE_EXISTS' && $e->status() === 409);
    });

    it('rejects a maximum discount on a fixed-amount coupon (acceptance 3, test 18)', function () {
        $this->asStaff($this->admin)->post(route('admin.coupons.store'), couponForm(['discount_type' => 'FIXED_AMOUNT', 'maximum_discount_amount' => '50']))
            ->assertSessionHasErrors('maximum_discount_amount');

        expect(Coupon::query()->count())->toBe(0);
    });

    it('accepts a fixed-amount coupon with no maximum, and a percentage coupon with one', function () {
        $this->asStaff($this->admin)->post(route('admin.coupons.store'), couponForm(['code' => 'FIX', 'discount_type' => 'FIXED_AMOUNT', 'discount_value' => '150.50']))->assertRedirect();
        $this->asStaff($this->admin)->post(route('admin.coupons.store'), couponForm(['code' => 'PCT', 'maximum_discount_amount' => '300']))->assertRedirect();

        expect(Coupon::query()->where('code', 'FIX')->first()->maximum_discount_amount)->toBeNull()
            ->and(Coupon::query()->where('code', 'PCT')->first()->maximum_discount_amount)->toBe('300.00');
    });

    it('rejects an end before the start, a percentage above 100 and a non-positive value', function (array $override, string $field) {
        $this->asStaff($this->admin)->post(route('admin.coupons.store'), couponForm($override))->assertSessionHasErrors($field);

        expect(Coupon::query()->count())->toBe(0);
    })->with([
        'end before start' => [['starts_at' => '2026-12-10T10:00', 'expires_at' => '2026-12-09T10:00'], 'expires_at'],
        'end equals start' => [['starts_at' => '2026-12-10T10:00', 'expires_at' => '2026-12-10T10:00'], 'expires_at'],
        'percentage over 100' => [['discount_value' => '100.01'], 'discount_value'],
        'zero value' => [['discount_value' => '0'], 'discount_value'],
        'negative value' => [['discount_value' => '-5'], 'discount_value'],
        'three decimals' => [['discount_value' => '5.125'], 'discount_value'],
        'text value' => [['discount_value' => 'ten'], 'discount_value'],
        'zero usage limit' => [['usage_limit' => '0'], 'usage_limit'],
        'zero per-customer limit' => [['per_customer_limit' => '0'], 'per_customer_limit'],
        'zero minimum order' => [['minimum_order_amount' => '0'], 'minimum_order_amount'],
        'code with a space' => [['code' => 'BAD CODE'], 'code'],
        'code with markup' => [['code' => '<b>X</b>'], 'code'],
        'missing name' => [['name' => ''], 'name'],
        'unknown type' => [['discount_type' => 'BOGO'], 'discount_type'],
    ]);

    it('accepts exactly 100 percent', function () {
        $this->asStaff($this->admin)->post(route('admin.coupons.store'), couponForm(['discount_value' => '100']))->assertSessionHasNoErrors()->assertRedirect();
    });

    it('rejects unknown fields, including a product restriction and a status (§8.12, §8.16)', function (string $field, mixed $value) {
        $this->asStaff($this->admin)->post(route('admin.coupons.store'), couponForm([$field => $value]))->assertSessionHasErrors($field);
        expect(Coupon::query()->count())->toBe(0);
    })->with([
        'discount amount' => ['discountAmount', '5'],
        'product eligibility' => ['product_eligibility', 'SPECIFIC_PRODUCTS'],
        'product ids' => ['product_ids', ['x']],
        'status' => ['status', 'ACTIVE'],
        'usage count' => ['usage_count', 0],
        'archived' => ['is_archived', true],
    ]);

    it('does not accept SPECIFIC_CUSTOMER: it has no way to name the customer yet', function () {
        $this->asStaff($this->admin)->post(route('admin.coupons.store'), couponForm(['customer_eligibility' => 'SPECIFIC_CUSTOMER']))->assertSessionHasErrors('customer_eligibility');
    });

    it('treats blank optional fields as no limit', function () {
        $this->asStaff($this->admin)->post(route('admin.coupons.store'), couponForm(['usage_limit' => '', 'per_customer_limit' => '', 'minimum_order_amount' => '', 'description' => '']))->assertRedirect();

        $coupon = Coupon::query()->firstOrFail();
        expect($coupon->usage_limit)->toBeNull()->and($coupon->per_customer_limit)->toBeNull()->and($coupon->minimum_order_amount)->toBeNull();
    });

    it('escapes what staff type when it is shown', function () {
        $this->asStaff($this->admin)->post(route('admin.coupons.store'), couponForm(['name' => '<script>alert(1)</script>']))->assertRedirect();
        $coupon = Coupon::query()->firstOrFail();

        $this->asStaff($this->admin)->get(route('admin.coupons.show', $coupon->id))->assertDontSee('<script>alert(1)</script>', false)->assertSee('&lt;script&gt;', false);
    });
});

describe('editing (§8.2)', function () {
    it('updates the fields, records who changed it, and keeps the draft or live status', function () {
        $coupon = Coupon::factory()->create(['code' => 'OLD1', 'created_by' => $this->admin->id]);

        $this->asStaff($this->manager)->patch(route('admin.coupons.update', $coupon->id), couponForm(['code' => 'new1', 'discount_value' => '15']))->assertForbidden();
        grant($this, 'coupon.update');
        $this->asStaff($this->manager)->patch(route('admin.coupons.update', $coupon->id), couponForm(['code' => 'new1', 'discount_value' => '15']))->assertRedirect();

        $coupon->refresh();
        expect($coupon->code)->toBe('NEW1')->and($coupon->discount_value)->toBe('15.00')->and($coupon->updated_by)->toBe($this->manager->id)
            ->and($coupon->created_by)->toBe($this->admin->id)->and($coupon->status)->toBe(CouponStatus::ACTIVE);
    });

    it('can keep its own code, but not take another coupon\'s', function () {
        $a = Coupon::factory()->create(['code' => 'AAA']);
        Coupon::factory()->create(['code' => 'BBB']);

        $this->asStaff($this->admin)->patch(route('admin.coupons.update', $a->id), couponForm(['code' => 'AAA']))->assertSessionHasNoErrors();
        $this->asStaff($this->admin)->patch(route('admin.coupons.update', $a->id), couponForm(['code' => 'bbb']))->assertSessionHasErrors('code');
        expect($a->refresh()->code)->toBe('AAA');
    });

    it('drops the maximum discount when a coupon becomes fixed amount, never storing the contradiction', function () {
        $coupon = Coupon::factory()->create(['maximum_discount_amount' => '300.00']);

        $this->asStaff($this->admin)->patch(route('admin.coupons.update', $coupon->id), couponForm(['code' => $coupon->code, 'discount_type' => 'FIXED_AMOUNT', 'discount_value' => '100']))->assertRedirect();

        expect($coupon->refresh()->maximum_discount_amount)->toBeNull();
    });

    it('refuses to edit or change an archived coupon', function () {
        $coupon = Coupon::factory()->create(['is_archived' => true, 'code' => 'ARCH']);

        $this->asStaff($this->admin)->patch(route('admin.coupons.update', $coupon->id), couponForm(['code' => 'ARCH', 'name' => 'Changed']))->assertSessionHasErrors('catalogue');
        $this->asStaff($this->admin)->post(route('admin.coupons.status', $coupon->id), ['status' => 'DISABLED'])->assertSessionHasErrors('catalogue');
        expect($coupon->refresh()->name)->not->toBe('Changed');
    });

    it('answers 404 for an unknown coupon', function () {
        $missing = '0198a1b2-0000-7000-8000-000000000001';

        $this->asStaff($this->admin)->get(route('admin.coupons.show', $missing))->assertNotFound();
        $this->asStaff($this->admin)->patch(route('admin.coupons.update', $missing), couponForm())->assertNotFound();
        $this->asStaff($this->admin)->delete(route('admin.coupons.destroy', $missing))->assertNotFound();
    });
});

describe('status (§8.6)', function () {
    it('only accepts ACTIVE or DISABLED: a coupon never goes back to DRAFT and EXPIRED is not a status', function (string $status) {
        $coupon = Coupon::factory()->create();

        $this->asStaff($this->admin)->post(route('admin.coupons.status', $coupon->id), ['status' => $status])->assertSessionHasErrors('status');
        expect($coupon->refresh()->status)->toBe(CouponStatus::ACTIVE);
    })->with(['DRAFT', 'EXPIRED', 'active', '']);

    it('shows an ACTIVE coupon past its end as Expired while its stored status stays ACTIVE, with no job (acceptance 5)', function () {
        Coupon::factory()->create(['code' => 'OLDONE', 'starts_at' => now()->subMonth(), 'expires_at' => now()->subDay()]);

        $this->asStaff($this->admin)->get(route('admin.coupons.index'))->assertSee('data-status="EXPIRED"', false);
        expect(DB::table('coupons')->where('code', 'OLDONE')->value('status'))->toBe('ACTIVE');
    });

    it('shows Scheduled, Draft and Disabled labels and keeps archived coupons out of the default list', function () {
        Coupon::factory()->create(['code' => 'SOON', 'starts_at' => now()->addDay(), 'expires_at' => now()->addMonth()]);
        Coupon::factory()->create(['code' => 'DRAFTY', 'status' => CouponStatus::DRAFT]);
        Coupon::factory()->create(['code' => 'OFFLINE', 'status' => CouponStatus::DISABLED]);
        Coupon::factory()->create(['code' => 'ARCHD', 'is_archived' => true]);

        $page = $this->asStaff($this->admin)->get(route('admin.coupons.index'));

        $page->assertSee('data-status="SCHEDULED"', false)->assertSee('data-status="DRAFT"', false)->assertSee('data-status="DISABLED"', false)
            ->assertSee('SOON')->assertDontSee('ARCHD');
        $this->asStaff($this->admin)->get(route('admin.coupons.index', ['status' => 'ARCHIVED']))->assertSee('ARCHD')->assertSee('data-status="ARCHIVED"', false);
    });
});

describe('list filters and pagination (§8.29)', function () {
    it('filters by status, discount type and a search of code or name', function () {
        Coupon::factory()->create(['code' => 'ALPHA', 'name' => 'Spring']);
        Coupon::factory()->fixedAmount()->create(['code' => 'BETA', 'name' => 'Winter']);
        Coupon::factory()->create(['code' => 'GAMMA', 'status' => CouponStatus::DRAFT]);

        $get = fn (array $q) => $this->asStaff($this->admin)->get(route('admin.coupons.index', $q));

        $get(['q' => 'wint'])->assertSee('BETA')->assertDontSee('ALPHA');
        $get(['q' => 'alph'])->assertSee('ALPHA')->assertDontSee('BETA');
        $get(['discount_type' => 'FIXED_AMOUNT'])->assertSee('BETA')->assertDontSee('ALPHA');
        $get(['status' => 'DRAFT'])->assertSee('GAMMA')->assertDontSee('ALPHA');
        $get(['status' => 'ACTIVE'])->assertSee('ALPHA')->assertDontSee('GAMMA');
    });

    it('treats LIKE wildcards in the search literally', function () {
        Coupon::factory()->create(['code' => 'REAL1']);

        $this->asStaff($this->admin)->get(route('admin.coupons.index', ['q' => '%']))->assertDontSee('REAL1');
    });

    it('rejects a pageSize over 100 and paginates', function () {
        Coupon::factory()->count(3)->create();

        $this->asStaff($this->admin)->get(route('admin.coupons.index', ['pageSize' => 101]))->assertSessionHasErrors('pageSize');
        $this->asStaff($this->admin)->get(route('admin.coupons.index', ['pageSize' => 2]))->assertOk()->assertSee('Next', false);
    });

    it('lists the columns the spec names', function () {
        Coupon::factory()->create(['code' => 'COLS', 'created_by' => $this->admin->id, 'usage_limit' => 10]);

        $page = $this->asStaff($this->admin)->get(route('admin.coupons.index'));

        foreach (['Code', 'Discount', 'Status', 'Starts', 'Ends', 'Used', 'Who', 'Created by', 'Created'] as $heading) {
            $page->assertSee($heading);
        }
        $page->assertSee('0 / 10');
    });
});

describe('delete vs archive (§8.9, acceptance 19, test 19)', function () {
    it('deletes an unused coupon', function () {
        $coupon = Coupon::factory()->create();

        $this->asStaff($this->admin)->delete(route('admin.coupons.destroy', $coupon->id))->assertRedirect(route('admin.coupons.index'))->assertSessionHas('status', 'Coupon deleted.');

        expect(Coupon::query()->whereKey($coupon->id)->exists())->toBeFalse();
    });

    it('archives a used coupon instead, keeps the row, and then it fails validation whatever its status', function () {
        $coupon = Coupon::factory()->create(['code' => 'USED1']);
        $usage = CouponUsage::factory()->create(['coupon_id' => $coupon->id]);

        $this->asStaff($this->admin)->delete(route('admin.coupons.destroy', $coupon->id))->assertRedirect(route('admin.coupons.show', $coupon->id));

        expect($coupon->refresh()->is_archived)->toBeTrue()->and($coupon->status)->toBe(CouponStatus::ACTIVE)
            ->and(CouponUsage::query()->whereKey($usage->id)->exists())->toBeTrue();
        $result = app(App\Services\Coupons\CouponValidator::class)->validate(new App\Services\Coupons\CouponValidationInput('USED1', [], null, false, now()->toImmutable()));
        expect($result->valid)->toBeFalse()->and($result->message)->toBe('Invalid coupon code.');
    });

    it('is safe to repeat on an archived coupon', function () {
        $coupon = Coupon::factory()->create();
        CouponUsage::factory()->create(['coupon_id' => $coupon->id]);

        $this->asStaff($this->admin)->delete(route('admin.coupons.destroy', $coupon->id))->assertRedirect();
        $this->asStaff($this->admin)->delete(route('admin.coupons.destroy', $coupon->id))->assertRedirect();

        expect(AuditLog::query()->where('entity_id', $coupon->id)->where('action', 'coupon_archived')->count())->toBe(1);
    });
});

describe('detail and usage (§8.30)', function () {
    it('shows usage against the limit and the number of different customers, not who they are', function () {
        $coupon = Coupon::factory()->create(['usage_limit' => 10]);
        $customer = Customer::factory()->create(['full_name' => 'Rahim Uddin']);
        foreach (range(1, 2) as $_) {
            CouponUsage::factory()->create(['coupon_id' => $coupon->id, 'order_id' => Order::factory()->create(['customer_id' => $customer->id])->id, 'customer_id' => $customer->id]);
        }
        DB::table('coupons')->where('id', $coupon->id)->update(['usage_count' => 2]);
        CouponUsage::factory()->create(['coupon_id' => $coupon->id]);
        DB::table('coupons')->where('id', $coupon->id)->update(['usage_count' => 3]);

        $page = $this->asStaff($this->admin)->get(route('admin.coupons.show', $coupon->id));

        $page->assertOk()->assertSee('3 / 10')->assertSee('Different customers')->assertDontSee('Rahim Uddin');
        expect(app(App\Services\Coupons\CouponService::class)->distinctCustomers($coupon->id))->toBe(2);
    });

    it('lists each redemption with its order number, newest first, paginated', function () {
        $coupon = Coupon::factory()->create();
        foreach (['AA1111', 'BB2222', 'CC3333'] as $i => $number) {
            $order = Order::factory()->create(['order_number' => $number]);
            CouponUsage::factory()->create(['coupon_id' => $coupon->id, 'order_id' => $order->id, 'customer_id' => $order->customer_id, 'discount_amount' => '120.00', 'used_at' => now()->subMinutes(10 - $i)]);
        }

        $page = $this->asStaff($this->admin)->get(route('admin.coupons.usages', $coupon->id))->assertOk();
        $page->assertSeeInOrder(['CC3333', 'BB2222', 'AA1111'])->assertSee('৳ 120.00');

        $this->asStaff($this->admin)->get(route('admin.coupons.usages', [$coupon->id, 'pageSize' => 2]))->assertSee('CC3333')->assertDontSee('AA1111');
        $this->asStaff($this->admin)->get(route('admin.coupons.usages', [$coupon->id, 'pageSize' => 500]))->assertSessionHasErrors('pageSize');
    });

    it('says so when a coupon has not been used', function () {
        $coupon = Coupon::factory()->create();

        $this->asStaff($this->admin)->get(route('admin.coupons.usages', $coupon->id))->assertSee('has not been used yet');
    });
});

describe('the admin form (acceptance 22, 25)', function () {
    it('has no product or category restriction control, and marks a specific customer as coming soon (§8.12)', function () {
        $page = $this->asStaff($this->admin)->get(route('admin.coupons.create'))->assertOk();

        $page->assertDontSee('product_eligibility', false)->assertDontSee('SPECIFIC_PRODUCTS', false)->assertDontSee('SPECIFIC_CATEGORIES', false)
            ->assertDontSee('category_ids', false)->assertDontSee('product_ids', false)
            ->assertSee('(coming soon)', false);
    });

    it('carries the percentage/fixed radios and hides the maximum for a fixed coupon through the form component', function () {
        $page = $this->asStaff($this->admin)->get(route('admin.coupons.create'))->assertOk();

        $page->assertSee('x-data="couponForm"', false)->assertSee('name="maximum_discount_amount"', false)->assertSee('x-show="isPercentage"', false)
            ->assertSee('value="FIXED_AMOUNT"', false);
    });

    it('fills the edit form with the saved values, in Bangladesh time', function () {
        $coupon = Coupon::factory()->create(['code' => 'FILLED', 'discount_value' => '12.50', 'starts_at' => '2026-12-01 03:00:00', 'expires_at' => '2027-01-01 17:59:00', 'minimum_order_amount' => '1500.00']);

        $this->asStaff($this->admin)->get(route('admin.coupons.show', $coupon->id))
            ->assertSee('value="FILLED"', false)->assertSee('value="12.5"', false)->assertSee('value="2026-12-01T09:00"', false)
            ->assertSee('value="2027-01-01T23:59"', false)->assertSee('value="1500"', false);
    });

    it('hides the edit, status and delete controls from staff without those permissions, and still refuses them', function () {
        $coupon = Coupon::factory()->create();

        $page = $this->asStaff($this->manager)->get(route('admin.coupons.show', $coupon->id))->assertOk();

        $page->assertDontSee('Save changes')->assertDontSee('Deactivate')->assertDontSee('value="DELETE"', false);
    });
});

describe('audit rows (§5.15 rule 10, acceptance, test 21)', function () {
    it('writes one row per create, update, status change and delete, with previous and new values', function () {
        $this->asStaff($this->admin)->post(route('admin.coupons.store'), couponForm(['code' => 'AUD1']))->assertRedirect();
        $coupon = Coupon::query()->where('code', 'AUD1')->firstOrFail();
        $this->asStaff($this->admin)->patch(route('admin.coupons.update', $coupon->id), couponForm(['code' => 'AUD1', 'discount_value' => '25']))->assertRedirect();
        $this->asStaff($this->admin)->post(route('admin.coupons.status', $coupon->id), ['status' => 'ACTIVE'])->assertRedirect();
        $this->asStaff($this->admin)->delete(route('admin.coupons.destroy', $coupon->id))->assertRedirect();

        $rows = AuditLog::query()->where('entity_type', 'coupon')->where('entity_id', $coupon->id)->orderBy('created_at')->orderBy('id')->get()->keyBy('action');

        expect($rows->keys()->sort()->values()->all())->toBe(['coupon_created', 'coupon_deleted', 'coupon_status_changed', 'coupon_updated'])
            ->and($rows['coupon_created']->new_value['code'])->toBe('AUD1')->and($rows['coupon_created']->actor_user_id)->toBe($this->admin->id)
            ->and($rows['coupon_updated']->previous_value['discount_value'])->toBe('20.00')->and($rows['coupon_updated']->new_value['discount_value'])->toBe('25.00')
            ->and($rows['coupon_status_changed']->previous_value)->toBe(['status' => 'DRAFT'])->and($rows['coupon_status_changed']->new_value)->toBe(['status' => 'ACTIVE'])
            ->and($rows['coupon_deleted']->previous_value['code'])->toBe('AUD1');
    });

    it('writes a coupon_archived row when a used coupon is archived', function () {
        $coupon = Coupon::factory()->create();
        CouponUsage::factory()->create(['coupon_id' => $coupon->id]);

        $this->asStaff($this->admin)->delete(route('admin.coupons.destroy', $coupon->id));

        expect(AuditLog::query()->where('entity_id', $coupon->id)->where('action', 'coupon_archived')->exists())->toBeTrue();
    });

    it('writes nothing when a change is refused', function () {
        $this->asStaff($this->admin)->post(route('admin.coupons.store'), couponForm(['discount_value' => '500']))->assertSessionHasErrors();

        expect(AuditLog::query()->where('entity_type', 'coupon')->count())->toBe(0);
    });
});
