<?php

use App\Enums\OtpPurpose;
use App\Mail\CustomerCodeMail;
use App\Models\OneTimeCode;
use App\Models\User;
use App\Services\Auth\CustomerAccountService;
use App\Services\Auth\OtpService;
use Database\Factories\UserFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;

/*
| Spec 08 acceptance 7-13, 18 and tests 1-5, 15, 16: the email OTP rules of 02-customer §2.5.
*/

uses(RefreshDatabase::class);

beforeEach(function () {
    Mail::fake();
    $this->user = User::factory()->customer()->create(['email' => 'amina@example.com', 'email_verified_at' => now()]);
    $this->service = app(CustomerAccountService::class);
});

function sentCode(): string
{
    $code = null;
    Mail::assertSent(CustomerCodeMail::class, function (CustomerCodeMail $mail) use (&$code) {
        $code = $mail->code;

        return true;
    });

    return (string) $code;
}

function wrongCode(string $right): string
{
    return $right === '000000' ? '111111' : '000000';
}

describe('OTP rules', function () {
    it('accepts a code before 10 minutes and rejects it after (acceptance 9, test 1)', function () {
        $this->service->requestPasswordReset('amina@example.com');
        $code = sentCode();

        $this->travel(9)->minutes();
        expect($this->service->verifyPasswordResetCode('amina@example.com', $code))->not->toBeNull();

        $this->travelBack();
        OneTimeCode::query()->update(['consumed_at' => null]);
        $this->travel(11)->minutes();
        expect($this->service->verifyPasswordResetCode('amina@example.com', $code))->toBeNull();
    });

    it('is single use (acceptance 10, test 2)', function () {
        $this->service->requestPasswordReset('amina@example.com');
        $code = sentCode();

        expect($this->service->verifyPasswordResetCode('amina@example.com', $code))->not->toBeNull()
            ->and($this->service->verifyPasswordResetCode('amina@example.com', $code))->toBeNull();
    });

    it('issues nothing for a fourth request in 15 minutes (acceptance 8, test 3)', function () {
        foreach (range(1, 4) as $i) {
            $this->service->requestPasswordReset('amina@example.com');
        }

        expect(OneTimeCode::query()->where('user_id', $this->user->id)->count())->toBe(3);
        Mail::assertSent(CustomerCodeMail::class, 3);
    });

    it('invalidates a code after 5 wrong attempts, even for the right code (acceptance 11, test 4)', function () {
        $this->service->requestPasswordReset('amina@example.com');
        $code = sentCode();

        foreach (range(1, 5) as $i) {
            expect($this->service->verifyPasswordResetCode('amina@example.com', wrongCode($code)))->toBeNull();
        }

        expect($this->service->verifyPasswordResetCode('amina@example.com', $code))->toBeNull()
            ->and(OneTimeCode::query()->sole()->invalidated_at)->not->toBeNull();
    });

    it('stores only a hash of the code (acceptance 12, test 5)', function () {
        $this->service->requestPasswordReset('amina@example.com');
        $code = sentCode();

        $row = (array) DB::table('one_time_codes')->first();
        expect(json_encode($row))->not->toContain('"'.$code.'"')
            ->and(Hash::check($code, $row['code_hash']))->toBeTrue()
            ->and($code)->toMatch('/^\d{6}$/');
    });

    it('keeps one live code per account: a new request supersedes the old one', function () {
        $this->service->requestPasswordReset('amina@example.com');
        $first = sentCode();
        Mail::fake();
        $this->service->requestPasswordReset('amina@example.com');

        expect($this->service->verifyPasswordResetCode('amina@example.com', $first))->toBeNull();
    });
});

describe('over HTTP', function () {
    it('answers forgot-password identically for a registered, an unknown and a malformed-but-valid email (acceptance 7, test 6)', function () {
        $bodies = [];
        foreach (['amina@example.com', 'nobody@example.com', 'a@b.co'] as $i => $email) {
            $response = $this->withServerVariables(['REMOTE_ADDR' => '10.2.0.'.($i + 1)])->postJson('/auth/forgot-password', ['email' => $email]);
            $response->assertOk()->assertExactJson(['requested' => true]);
            $bodies[] = $response->getContent();
        }

        expect(array_unique($bodies))->toHaveCount(1);
    });

    it('redirects the form post to the code page with the same status text for every address', function () {
        $statuses = [];
        foreach (['amina@example.com', 'nobody@example.com'] as $i => $email) {
            $response = $this->withServerVariables(['REMOTE_ADDR' => '10.3.0.'.($i + 1)])->post('/auth/forgot-password', ['email' => $email]);
            $response->assertRedirect('/auth/verify-otp');
            $statuses[] = session('status');
        }

        expect($statuses[0])->toBe($statuses[1]);
    });

    it('resets the password end to end and ends the other sessions (acceptance 13, test 15)', function () {
        $this->service->requestPasswordReset('amina@example.com');
        $code = sentCode();
        DB::table('sessions')->insert(['id' => 'other-device', 'user_id' => $this->user->id, 'payload' => '', 'last_activity' => time()]);

        $this->post('/auth/verify-otp', ['email' => 'amina@example.com', 'code' => $code])->assertRedirect('/auth/reset-password');
        $this->post('/auth/reset-password', ['new_password' => 'Brand-New-Pass-77', 'new_password_confirmation' => 'Brand-New-Pass-77'])
            ->assertRedirect('/auth/login');

        expect(Hash::check('Brand-New-Pass-77', $this->user->fresh()->password_hash))->toBeTrue()
            ->and(DB::table('sessions')->where('user_id', $this->user->id)->count())->toBe(0);
        $this->post('/auth/login', ['phone_number' => $this->user->phone_number, 'password' => 'Brand-New-Pass-77'])->assertRedirect('/account');
    });

    it('cannot reach the reset step without a verified code', function () {
        $this->get('/auth/reset-password')->assertRedirect('/auth/forgot-password');
        $this->postJson('/auth/reset-password', ['new_password' => 'Brand-New-Pass-77', 'new_password_confirmation' => 'Brand-New-Pass-77'])
            ->assertStatus(400)->assertJsonPath('error.code', 'INVALID_RESET_GRANT');
    });

    it('spends the reset grant once', function () {
        $this->service->requestPasswordReset('amina@example.com');
        $grant = $this->service->verifyPasswordResetCode('amina@example.com', sentCode());

        expect($this->service->resetPassword($grant, 'Brand-New-Pass-77'))->toBeTrue()
            ->and($this->service->resetPassword($grant, 'Other-New-Pass-88'))->toBeFalse()
            ->and(Hash::check('Brand-New-Pass-77', $this->user->fresh()->password_hash))->toBeTrue();
    });

    it('rejects an expired reset grant', function () {
        $this->service->requestPasswordReset('amina@example.com');
        $grant = $this->service->verifyPasswordResetCode('amina@example.com', sentCode());

        $this->travel(11)->minutes();
        expect($this->service->resetPassword($grant, 'Brand-New-Pass-77'))->toBeFalse();
    });

    it('limits OTP requests and verifications per account (test 17)', function () {
        foreach (range(1, 3) as $i) {
            $this->postJson('/auth/forgot-password', ['email' => 'amina@example.com'])->assertOk();
        }
        $this->postJson('/auth/forgot-password', ['email' => 'amina@example.com'])->assertStatus(429)->assertHeader('Retry-After');

        foreach (range(1, 5) as $i) {
            $this->postJson('/auth/verify-otp', ['email' => 'amina@example.com', 'code' => '123456'])->assertStatus(400);
        }
        $this->postJson('/auth/verify-otp', ['email' => 'amina@example.com', 'code' => '123456'])->assertStatus(429);
    });
});

describe('unconfirmed email (acceptance 18, test 16)', function () {
    it('never receives a reset code', function () {
        $this->user->forceFill(['email' => 'pending@example.com', 'email_verified_at' => null])->save();

        $this->service->requestPasswordReset('pending@example.com');

        Mail::assertNothingSent();
        expect(OneTimeCode::query()->count())->toBe(0);
    });

    it('does not change the account email until the link is opened', function () {
        $this->service->requestEmailChange($this->user, 'new@example.com');
        $link = null;
        Mail::assertSent(CustomerCodeMail::class, function ($mail) use (&$link) {
            $link = $mail->link;

            return true;
        });

        expect($this->user->fresh()->email)->toBe('amina@example.com');
        $this->service->requestPasswordReset('new@example.com');
        Mail::assertSent(CustomerCodeMail::class, 1);

        $this->get($link)->assertRedirect('/auth/login');
        expect($this->user->fresh()->email)->toBe('new@example.com')
            ->and($this->user->fresh()->email_verified_at)->not->toBeNull();

        // A second use of the link changes nothing.
        $this->get($link)->assertRedirect('/auth/login');
    });

    it('rejects an expired confirmation link', function () {
        $this->service->requestEmailChange($this->user, 'new@example.com');
        $link = null;
        Mail::assertSent(CustomerCodeMail::class, function ($mail) use (&$link) {
            $link = $mail->link;

            return true;
        });

        $this->travel(25)->hours();
        $this->get($link);
        expect($this->user->fresh()->email)->toBe('amina@example.com');
    });
});

it('changes the password from the account and keeps only the current session (test 15)', function () {
    $this->actingAs($this->user, 'customer');
    DB::table('sessions')->insert(['id' => 'other-device', 'user_id' => $this->user->id, 'payload' => '', 'last_activity' => time()]);

    $this->post('/account/change-password', [
        'current_password' => UserFactory::PASSWORD,
        'new_password' => 'Brand-New-Pass-77', 'new_password_confirmation' => 'Brand-New-Pass-77',
    ])->assertRedirect('/account');

    expect(DB::table('sessions')->where('id', 'other-device')->exists())->toBeFalse()
        ->and(Hash::check('Brand-New-Pass-77', $this->user->fresh()->password_hash))->toBeTrue();
});

it('refuses a password change with the wrong current password', function () {
    $this->actingAs($this->user, 'customer');

    $this->from('/account/change-password')->post('/account/change-password', [
        'current_password' => 'Not-The-Password-1',
        'new_password' => 'Brand-New-Pass-77', 'new_password_confirmation' => 'Brand-New-Pass-77',
    ])->assertSessionHasErrors('current_password');

    expect(Hash::check(UserFactory::PASSWORD, $this->user->fresh()->password_hash))->toBeTrue();
});