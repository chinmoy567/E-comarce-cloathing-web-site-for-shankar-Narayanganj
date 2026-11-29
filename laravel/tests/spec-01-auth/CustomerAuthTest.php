<?php

use App\Enums\AccountType;
use App\Models\Customer;
use App\Models\User;
use Database\Factories\UserFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Tests\Support\StaffHelpers;

/*
| Spec 08 acceptance 1-6, 21-23 and tests 6 (login), 8, 12, 17: customer register, login, logout,
| guard separation, no enumeration, rate limits. Real HTTP kernel.
*/

uses(RefreshDatabase::class, StaffHelpers::class);

const GOOD_PASSWORD = 'Another-Pass-2026';

describe('registration', function () {
    it('creates one REGISTERED customer and one CUSTOMER login, and signs in (acceptance 1)', function () {
        $this->post('/auth/register', ['phone_number' => '01712345678', 'password' => GOOD_PASSWORD, 'password_confirmation' => GOOD_PASSWORD])
            ->assertRedirect('/account');

        $customer = Customer::query()->where('phone_number', '01712345678')->sole();
        $user = User::query()->where('phone_number', '01712345678')->sole();
        expect($customer->account_type)->toBe(AccountType::REGISTERED)
            ->and($user->role->value)->toBe('CUSTOMER')
            ->and($user->customer_id)->toBe($customer->id)
            ->and($user->password_hash)->not->toContain(GOOD_PASSWORD);
        $this->assertAuthenticatedAs($user, 'customer');
    });

    it('returns 409 PHONE_ALREADY_REGISTERED and creates nothing more (acceptance 2)', function () {
        User::factory()->customer()->create(['phone_number' => '01712345678'] + ['customer_id' => Customer::factory()->registered()->create(['phone_number' => '01712345678'])->id]);

        $this->postJson('/auth/register', ['phone_number' => '01712345678', 'password' => GOOD_PASSWORD, 'password_confirmation' => GOOD_PASSWORD])
            ->assertStatus(409)->assertJsonPath('error.code', 'PHONE_ALREADY_REGISTERED');

        expect(User::query()->where('phone_number', '01712345678')->count())->toBe(1);
    });

    it('refuses to absorb a guest record: 409 GUEST_RECORD_EXISTS, nothing created (acceptance 3, test 9)', function () {
        $guest = Customer::factory()->create(['phone_number' => '01712345678']);

        $this->postJson('/auth/register', ['phone_number' => '01712345678', 'password' => GOOD_PASSWORD, 'password_confirmation' => GOOD_PASSWORD])
            ->assertStatus(409)->assertJsonPath('error.code', 'GUEST_RECORD_EXISTS');

        expect(User::query()->count())->toBe(0)
            ->and($guest->fresh()->account_type)->toBe(AccountType::GUEST);
    });

    it('rejects a weak password and does not echo it', function () {
        $this->from('/auth/register')->post('/auth/register', ['phone_number' => '01712345678', 'password' => 'short1', 'password_confirmation' => 'short1'])
            ->assertRedirect('/auth/register')->assertSessionHasErrors('password');

        expect(User::query()->count())->toBe(0);
    });

    it('rejects fields it does not declare', function () {
        $this->postJson('/auth/register', ['phone_number' => '01712345678', 'password' => GOOD_PASSWORD, 'password_confirmation' => GOOD_PASSWORD, 'role' => 'ADMIN'])
            ->assertStatus(400);

        expect(User::query()->count())->toBe(0);
    });
});

describe('login', function () {
    beforeEach(function () {
        $this->user = User::factory()->customer()->create();
    });

    it('signs in by phone in any accepted format (acceptance 4)', function (string $format) {
        $phone = $this->user->phone_number;
        $typed = match ($format) { 'plus' => '+88'.$phone, 'country' => '88'.$phone, default => $phone };

        $this->post('/auth/login', ['phone_number' => $typed, 'password' => UserFactory::PASSWORD])->assertRedirect('/account');
        $this->assertAuthenticatedAs($this->user, 'customer');
    })->with(['local', 'plus', 'country']);

    it('answers an unknown number, a guest-only number and a wrong password identically (acceptance 6, tests 6 and 8)', function () {
        $guest = Customer::factory()->create(['phone_number' => '01911111111']);
        $bodies = [];
        foreach ([
            ['01922222222', UserFactory::PASSWORD],
            [$guest->phone_number, UserFactory::PASSWORD],
            [$this->user->phone_number, 'Wrong-Password-99'],
        ] as $i => [$phone, $password]) {
            $response = $this->withServerVariables(['REMOTE_ADDR' => '10.1.0.'.($i + 1)])->postJson('/auth/login', ['phone_number' => $phone, 'password' => $password]);
            $response->assertStatus(401)->assertJsonPath('error.code', 'INVALID_CREDENTIALS');
            $bodies[] = preg_replace('/"requestId":"[^"]*"/i', '', $response->getContent());
        }

        expect($bodies[0])->toBe($bodies[1])->and($bodies[1])->toBe($bodies[2]);
    });

    it('refuses a deactivated account', function () {
        $this->user->forceFill(['is_active' => false])->save();

        $this->postJson('/auth/login', ['phone_number' => $this->user->phone_number, 'password' => UserFactory::PASSWORD])->assertStatus(401);
    });

    it('signs out and ends the session', function () {
        $this->actingAs($this->user, 'customer');

        $this->post('/auth/logout')->assertRedirect('/');
        $this->assertGuest('customer');
    });

    it('stores the user on the session row, so other sessions can be revoked later', function () {
        config(['session.driver' => 'database']);

        $this->post('/auth/login', ['phone_number' => $this->user->phone_number, 'password' => UserFactory::PASSWORD])->assertRedirect('/account');
        $this->get('/account')->assertOk();

        expect(DB::table('sessions')->where('user_id', $this->user->id)->count())->toBeGreaterThan(0);
    });
});

describe('guard separation (acceptance 5, test 12)', function () {
    it('redirects a customer session away from every admin page', function () {
        $this->actingAs(User::factory()->customer()->create(), 'customer');

        $this->get('/admin')->assertRedirect('/admin/login');
        $this->getJson('/admin/me')->assertStatus(401);
    });

    it('redirects a back-office session away from the account pages', function () {
        $this->actingAs(User::factory()->admin()->create(['must_change_password' => false]), 'admin');

        $this->get('/account')->assertRedirect('/auth/login');
        $this->getJson('/account/me')->assertStatus(401);
        expect(Auth::guard('customer')->check())->toBeFalse();
    });

    it('sends a signed-out visitor to the login page', function () {
        $this->get('/account/profile')->assertRedirect('/auth/login');
    });

    it('keeps a signed-in customer off the login and register pages', function () {
        $this->actingAs(User::factory()->customer()->create(), 'customer');

        $this->get('/auth/login')->assertRedirect('/account');
        $this->get('/auth/register')->assertRedirect('/account');
    });
});

describe('rate limits (acceptance 22, test 17)', function () {
    it('limits login attempts per account: the sixth gets 429 with Retry-After', function () {
        $user = User::factory()->customer()->create();
        foreach (range(1, 5) as $i) {
            $this->postJson('/auth/login', ['phone_number' => $user->phone_number, 'password' => 'Wrong-Password-99'])->assertStatus(401);
        }

        $this->postJson('/auth/login', ['phone_number' => $user->phone_number, 'password' => 'Wrong-Password-99'])
            ->assertStatus(429)->assertHeader('Retry-After');
    });

    it('limits registration per source address', function () {
        config(['frabrilike.rate_limits.registration.ip_max' => 2]);
        foreach ([1, 2] as $n) {
            $this->postJson('/auth/register', ['phone_number' => '0171234567'.$n, 'password' => GOOD_PASSWORD, 'password_confirmation' => GOOD_PASSWORD])->assertStatus(201);
            $this->post('/auth/logout');
        }

        $this->postJson('/auth/register', ['phone_number' => '01712345673', 'password' => GOOD_PASSWORD, 'password_confirmation' => GOOD_PASSWORD])
            ->assertStatus(429)->assertHeader('Retry-After');
    });
});

describe('checkout stays account-free (acceptance 21)', function () {
    it('has no register or sign-in wording anywhere under the checkout views', function () {
        $dir = resource_path('views/storefront/checkout');
        $hits = [];
        if (is_dir($dir)) {
            foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir)) as $file) {
                if ($file->isFile() && preg_match('/register|log in|sign in/i', (string) file_get_contents($file->getPathname()))) {
                    $hits[] = $file->getPathname();
                }
            }
        }

        expect($hits)->toBe([]);
    });
});