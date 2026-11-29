<?php

use App\Enums\AccountType;
use App\Models\Customer;
use App\Models\Order;
use App\Models\User;
use App\Services\Auth\CustomerAccountService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

/*
| Spec 08 acceptance 19, 20 and tests 9-11 (02-customer §2.9.8): a guest record is claimed only by
| proving a matching Order Number for that phone (no SMS provider exists; Open question 1).
*/

uses(RefreshDatabase::class);

const CLAIM_PASSWORD = 'Claimed-Pass-2026';

beforeEach(function () {
    $this->guest = Customer::factory()->create(['phone_number' => '01712345678']);
    $this->order = Order::factory()->create(['customer_id' => $this->guest->id, 'order_number' => 'FB-100001']);
    $this->other = Customer::factory()->create(['phone_number' => '01812345678']);
    $this->otherOrder = Order::factory()->create(['customer_id' => $this->other->id, 'order_number' => 'FB-200002']);
});

function claim(object $test, string $phone, string $order, string $password = CLAIM_PASSWORD)
{
    return $test->postJson('/auth/claim', ['phone_number' => $phone, 'order_number' => $order, 'password' => $password, 'password_confirmation' => $password]);
}

it('claims the existing record with a matching order number and reuses its id (acceptance 19, test 10)', function () {
    claim($this, '01712345678', 'fb-100001')->assertStatus(201);

    $user = User::query()->where('phone_number', '01712345678')->sole();
    expect($user->customer_id)->toBe($this->guest->id)
        ->and($this->guest->fresh()->account_type)->toBe(AccountType::REGISTERED)
        ->and(Customer::query()->where('phone_number', '01712345678')->count())->toBe(1)
        ->and(Order::query()->find($this->order->id)->customer_id)->toBe($this->guest->id);
    $this->assertAuthenticatedAs($user, 'customer');
});

it('rejects an order number that belongs to a different phone (test 10)', function () {
    claim($this, '01712345678', 'FB-200002')->assertStatus(400);

    expect(User::query()->count())->toBe(0)
        ->and($this->guest->fresh()->account_type)->toBe(AccountType::GUEST);
});

it('rejects a claim with no valid order number, creating no login (acceptance 20)', function () {
    claim($this, '01712345678', 'FB-NOPE')->assertStatus(400);
    $this->postJson('/auth/claim', ['phone_number' => '01712345678', 'password' => CLAIM_PASSWORD, 'password_confirmation' => CLAIM_PASSWORD])->assertStatus(400);

    expect(User::query()->count())->toBe(0);
});

it('answers an unknown phone, a registered phone and a wrong order number identically (test 6)', function () {
    $registered = User::factory()->customer()->create();
    $bodies = [];
    foreach ([['01955555555', 'FB-100001'], [$registered->phone_number, 'FB-100001'], ['01712345678', 'FB-WRONG']] as $i => [$phone, $order]) {
        $response = $this->withServerVariables(['REMOTE_ADDR' => '10.4.0.'.($i + 1)])->postJson('/auth/claim', [
            'phone_number' => $phone, 'order_number' => $order, 'password' => CLAIM_PASSWORD, 'password_confirmation' => CLAIM_PASSWORD,
        ]);
        $response->assertStatus(400);
        $bodies[] = preg_replace('/"requestId":"[^"]*"/i', '', $response->getContent());
    }

    expect(array_unique($bodies))->toHaveCount(1);
});

it('leaves neither a login nor a flipped account type when the claim fails midway (test 11)', function () {
    // The login insert fails on the unique index (a login already owns this phone), after the checks passed.
    DB::table('users')->insert([
        'id' => (string) Illuminate\Support\Str::uuid(), 'role' => 'CUSTOMER', 'phone_number' => '01712345678',
        'password_hash' => 'x', 'customer_id' => Customer::factory()->registered()->create()->id,
    ]);

    expect(fn () => app(CustomerAccountService::class)->claimGuest('01712345678', 'FB-100001', CLAIM_PASSWORD))->toThrow(App\Exceptions\Conflict::class);

    expect(User::query()->where('customer_id', $this->guest->id)->exists())->toBeFalse()
        ->and($this->guest->fresh()->account_type)->toBe(AccountType::GUEST);
});

it('cannot be done twice for the same record', function () {
    claim($this, '01712345678', 'FB-100001')->assertStatus(201);
    $this->post('/auth/logout');

    claim($this, '01712345678', 'FB-100001')->assertStatus(400);
    expect(User::query()->where('phone_number', '01712345678')->count())->toBe(1);
});