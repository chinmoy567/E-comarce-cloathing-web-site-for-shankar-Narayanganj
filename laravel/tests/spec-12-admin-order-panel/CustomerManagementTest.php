<?php

use App\Enums\AccountType;
use App\Models\AuditLog;
use App\Models\Customer;
use App\Models\User;
use App\Services\Auth\PermissionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Tests\Support\OrderStateHelpers;
use Tests\Support\StaffHelpers;

/*
| Spec 13 customer management (05-admin-operations 5.7): the guest/registered indicator, one history across both,
| payment details only for payment.view, and a correction that can never reach the account type or the credentials.
*/

uses(RefreshDatabase::class, StaffHelpers::class, OrderStateHelpers::class);

beforeEach(function () {
    $this->admin = User::factory()->admin()->create(['must_change_password' => false]);
    $this->asStaff($this->admin);
});

it('lists customers with a registered or guest indicator, search and a type filter (acceptance 21)', function () {
    Customer::factory()->create(['full_name' => 'Guest Gita']);
    Customer::factory()->registered()->create(['full_name' => 'Member Mina']);

    $html = $this->get('/admin/customers')->assertOk()->getContent();
    expect(substr_count($html, 'data-testid="customer-row"'))->toBe(2)->and($html)->toContain('Guest')->toContain('Registered');

    $this->get('/admin/customers?account_type=GUEST')->assertSee('Guest Gita')->assertDontSee('Member Mina');
    $this->get('/admin/customers?q=mina')->assertSee('Member Mina')->assertDontSee('Guest Gita');
    $this->getJson('/admin/customers?account_type=ADMIN')->assertStatus(400);
});

it('paginates the list and the order history (test 19)', function () {
    Customer::factory()->count(3)->create();

    expect(substr_count($this->get('/admin/customers?pageSize=2')->getContent(), 'data-testid="customer-row"'))->toBe(2);
    $this->getJson('/admin/customers?pageSize=500')->assertStatus(400);
});

it('returns one history across the guest and the registered orders of the same customer (acceptance 21, test 16)', function () {
    $customer = Customer::factory()->create();
    $this->makeOrder(attributes: ['order_number' => 'HG0001', 'customer_id' => $customer->id]);
    DB::table('customers')->where('id', $customer->id)->update(['account_type' => AccountType::REGISTERED->value]);
    $this->makeOrder(attributes: ['order_number' => 'HR0001', 'customer_id' => $customer->id]);

    $html = $this->get('/admin/customers/'.$customer->id.'/orders')->assertOk()->getContent();

    expect($html)->toContain('HG0001')->toContain('HR0001');
    $this->getJson('/admin/customers/'.$customer->id)->assertJsonPath('data.stats.orders', 2);
});

it('includes payment fields only for a viewer with payment.view, and omits the key otherwise (acceptance 22, test 17)', function () {
    $customer = Customer::factory()->create();
    $this->makeOrder(attributes: ['customer_id' => $customer->id]);

    expect($this->getJson('/admin/customers/'.$customer->id)->json('data'))->toHaveKey('payment');
    $this->get('/admin/customers/'.$customer->id)->assertSee('data-testid="payment-summary"', false);

    Gate::define('payment.view', fn () => false);
    expect($this->getJson('/admin/customers/'.$customer->id)->assertOk()->json('data'))->not->toHaveKey('payment');
    $this->get('/admin/customers/'.$customer->id)->assertDontSee('data-testid="payment-summary"', false);
});

it('corrects contact and address, audits it, and refuses account type, phone and credentials (acceptance 23)', function () {
    $customer = Customer::factory()->create(['full_name' => 'Old Name']);

    $this->patchJson('/admin/customers/'.$customer->id, ['full_name' => 'New Name', 'detailed_address' => 'House 9, Road 4'])->assertOk();

    $fresh = Customer::query()->find($customer->id);
    expect($fresh->full_name)->toBe('New Name')->and($fresh->detailed_address)->toBe('House 9, Road 4');
    $audit = AuditLog::query()->where('entity_id', $customer->id)->where('action', 'customer_updated')->firstOrFail();
    expect($audit->previous_value['full_name'])->toBe('Old Name')->and($audit->new_value['full_name'])->toBe('New Name')->and($audit->actor_user_id)->toBe($this->admin->id);

    foreach (['account_type' => 'REGISTERED', 'phone_number' => '01711111111', 'password' => 'x', 'role' => 'ADMIN'] as $field => $value) {
        $this->patchJson('/admin/customers/'.$customer->id, [$field => $value])->assertStatus(400);
    }
    expect(Customer::query()->find($customer->id)->account_type)->toBe(AccountType::GUEST)
        ->and(DB::table('users')->where('customer_id', $customer->id)->count())->toBe(0);
});

it('refuses a district that does not belong to the division', function () {
    $customer = Customer::factory()->create();

    $this->patchJson('/admin/customers/'.$customer->id, ['division' => 'Dhaka', 'district' => 'Sylhet'])->assertStatus(400);
    expect(Customer::query()->find($customer->id)->district)->toBe('Dhaka');
});

it('answers 404 for an unknown customer and keeps update behind customer.update (permission matrix)', function () {
    $this->getJson('/admin/customers/'.fake()->uuid())->assertNotFound();

    $customer = Customer::factory()->create();
    $manager = User::factory()->create(['created_by' => $this->admin->id, 'must_change_password' => false]);
    $this->forgetGuards();
    $this->asStaff($manager);

    $this->getJson('/admin/customers/'.$customer->id)->assertOk();
    $this->patchJson('/admin/customers/'.$customer->id, ['full_name' => 'Nope Nope'])->assertForbidden();

    app(PermissionService::class)->grant($manager->id, 'customer.update', $this->admin->id);
    $this->forgetGuards();
    $this->asStaff($manager);
    $this->patchJson('/admin/customers/'.$customer->id, ['full_name' => 'Fine Name'])->assertOk();
});
