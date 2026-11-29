<?php

use App\Enums\PermissionKey;
use App\Mail\CustomerCodeMail;
use App\Models\AuditLog;
use App\Models\Customer;
use App\Models\User;
use App\Services\Auth\CustomerAccountService;
use Database\Factories\UserFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;

/*
| Spec 08 acceptance 17, tests 18-21 (02-customer §2.6): phone change needs re-authentication
| and an email code; with no email it is a staff action with an audit entry.
*/

uses(RefreshDatabase::class);

beforeEach(function () {
    Mail::fake();
    $this->user = User::factory()->customer()->create(['email' => 'amina@example.com', 'email_verified_at' => now()]);
    $this->actingAs($this->user, 'customer');
    $this->oldPhone = $this->user->phone_number;
});

function phoneCode(): string
{
    $code = null;
    Mail::assertSent(CustomerCodeMail::class, function ($mail) use (&$code) {
        $code = $mail->code;

        return true;
    });

    return (string) $code;
}

it('moves both the login and the customer record to the new number (acceptance 17)', function () {
    $this->post('/account/phone-change/request', ['phone_number' => '01733333333', 'current_password' => UserFactory::PASSWORD])->assertRedirect();
    $this->post('/account/phone-change/confirm', ['phone_number' => '01733333333', 'current_password' => UserFactory::PASSWORD, 'code' => phoneCode()])
        ->assertRedirect('/account');

    expect($this->user->fresh()->phone_number)->toBe('01733333333')
        ->and(Customer::query()->find($this->user->customer_id)->phone_number)->toBe('01733333333');
});

it('rejects a number held by any customer record, guest or registered (test 18)', function (bool $registered) {
    $holder = $registered ? Customer::factory()->registered()->create(['phone_number' => '01744444444']) : Customer::factory()->create(['phone_number' => '01744444444']);

    $this->postJson('/account/phone-change/request', ['phone_number' => '01744444444', 'current_password' => UserFactory::PASSWORD])
        ->assertStatus(409)->assertJsonPath('error.code', 'PHONE_IN_USE');

    expect($holder->fresh()->phone_number)->toBe('01744444444')->and($this->user->fresh()->phone_number)->toBe($this->oldPhone);
})->with([true, false]);

it('needs the current password even with a valid code (test 19)', function () {
    $this->post('/account/phone-change/request', ['phone_number' => '01733333333', 'current_password' => UserFactory::PASSWORD]);
    $code = phoneCode();

    $this->post('/account/phone-change/confirm', ['phone_number' => '01733333333', 'current_password' => 'Not-The-Password-1', 'code' => $code])
        ->assertSessionHasErrors('current_password');
    $this->post('/account/phone-change/request', ['phone_number' => '01733333333', 'current_password' => 'Not-The-Password-1'])
        ->assertSessionHasErrors('current_password');

    expect($this->user->fresh()->phone_number)->toBe($this->oldPhone);
});

it('rejects a wrong code and a code issued for a different number', function () {
    $this->post('/account/phone-change/request', ['phone_number' => '01733333333', 'current_password' => UserFactory::PASSWORD]);
    $code = phoneCode();

    $this->post('/account/phone-change/confirm', ['phone_number' => '01733333333', 'current_password' => UserFactory::PASSWORD, 'code' => $code === '000000' ? '111111' : '000000'])
        ->assertSessionHasErrors('code');
    $this->post('/account/phone-change/confirm', ['phone_number' => '01755555555', 'current_password' => UserFactory::PASSWORD, 'code' => $code])
        ->assertSessionHasErrors('code');

    expect($this->user->fresh()->phone_number)->toBe($this->oldPhone);
});

it('is not self-service with no email on file: 409 NO_VERIFICATION_CHANNEL (test 20)', function () {
    $this->user->forceFill(['email' => null, 'email_verified_at' => null])->save();

    $this->postJson('/account/phone-change/request', ['phone_number' => '01733333333', 'current_password' => UserFactory::PASSWORD])
        ->assertStatus(409)->assertJsonPath('error.code', 'NO_VERIFICATION_CHANNEL');

    Mail::assertNothingSent();
});

it('is not self-service with an unconfirmed email either', function () {
    $this->user->forceFill(['email_verified_at' => null])->save();

    $this->postJson('/account/phone-change/request', ['phone_number' => '01733333333', 'current_password' => UserFactory::PASSWORD])
        ->assertStatus(409)->assertJsonPath('error.code', 'NO_VERIFICATION_CHANNEL');
});

it('lets staff change it for a customer with no email, and audits actor and both numbers (test 20)', function () {
    $this->user->forceFill(['email' => null, 'email_verified_at' => null])->save();
    $staff = User::factory()->admin()->create();

    app(CustomerAccountService::class)->changePhoneByStaff($staff, $this->user->customer_id, '01766666666');

    expect($this->user->fresh()->phone_number)->toBe('01766666666')
        ->and(Customer::query()->find($this->user->customer_id)->phone_number)->toBe('01766666666');
    $log = AuditLog::query()->where('action', 'customer_phone_changed_by_staff')->sole();
    expect($log->actor_user_id)->toBe($staff->id)
        ->and($log->previous_value['phone_number'])->toBe($this->oldPhone)
        ->and($log->new_value['phone_number'])->toBe('01766666666');
});

it('knows customer.update is the staff permission for this', function () {
    expect(PermissionKey::CUSTOMER_UPDATE->value)->toBe('customer.update');
});