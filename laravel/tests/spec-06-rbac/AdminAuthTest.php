<?php

use App\Models\AuditLog;
use App\Models\User;
use App\Services\Auth\StaffSessions;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Tests\Support\StaffHelpers;

/*
| Spec 03 acceptance 5 to 8, 18, 19 and tests 11 to 13: back-office login,
| first-login password change, guard separation, session revocation. Goes
| through the real HTTP kernel (middleware, guards, sessions).
*/

uses(RefreshDatabase::class, StaffHelpers::class);

beforeEach(function () {
    $this->admin = User::factory()->admin()->create(['must_change_password' => false]);
    $this->manager = User::factory()->create(['created_by' => $this->admin->id, 'must_change_password' => false]);
});

function loginAs(object $test, User $user, ?string $password = null)
{
    return $test->post('/admin/login', ['user_identifier' => $user->user_identifier, 'password' => $password ?? Database\Factories\UserFactory::PASSWORD]);
}

describe('login', function () {
    it('shows the login page, noindex, with a CSRF token', function () {
        $this->get('/admin/login')->assertOk()
            ->assertSee('name="_token"', false)
            ->assertSee('noindex', false)
            ->assertSee('Sign in');
    });

    it('signs in with the right credentials and lands on the dashboard', function () {
        loginAs($this, $this->admin)->assertRedirect('/admin');

        $this->assertAuthenticatedAs($this->admin, 'admin');
        expect($this->admin->fresh()->last_login_at)->not->toBeNull()
            ->and(AuditLog::query()->where('action', 'admin_login')->where('entity_id', $this->admin->id)->exists())->toBeTrue();
    });

    it('sends an account that must change its password straight to the change page (acceptance 5)', function () {
        $this->admin->forceFill(['must_change_password' => true])->save();

        loginAs($this, $this->admin)->assertRedirect('/admin/change-password');
    });

    it('answers a wrong password, an unknown User ID and a deactivated account identically (acceptance 7, test 12)', function () {
        $inactive = User::factory()->inactive()->create(['created_by' => $this->admin->id]);

        $responses = [
            $this->post('/admin/login', ['user_identifier' => $this->admin->user_identifier, 'password' => 'wrong-Password-1']),
            $this->post('/admin/login', ['user_identifier' => 'nobody.here', 'password' => 'wrong-Password-1']),
            loginAs($this, $inactive),
        ];

        foreach ($responses as $response) {
            $response->assertRedirect()->assertSessionHasErrors(['credentials' => 'Invalid user ID or password.']);
            expect($response->headers->get('Location'))->toBe($responses[0]->headers->get('Location'));
        }
        $this->assertGuest('admin');
    });

    it('records a failed attempt as an auth_failure event without the typed password or User ID', function () {
        $this->post('/admin/login', ['user_identifier' => 'typed.identifier', 'password' => 'typed-Password-123']);

        $row = AuditLog::query()->where('action', 'auth_failure')->firstOrFail();
        expect(json_encode($row->toArray()))->not->toContain('typed-Password-123')->not->toContain('typed.identifier');
    });

    it('never accepts a customer login on the back-office form', function () {
        $customerUser = User::factory()->customer()->create(['user_identifier' => null]);

        $this->post('/admin/login', ['user_identifier' => $customerUser->phone_number, 'password' => Database\Factories\UserFactory::PASSWORD])
            ->assertSessionHasErrors('credentials');
        $this->assertGuest('admin');
    });

    it('rejects unknown fields on the login form', function () {
        $this->post('/admin/login', ['user_identifier' => 'a', 'password' => 'b', 'role' => 'ADMIN'])->assertSessionHasErrors('role');
    });

    it('sets only the session cookie, http-only, and no credential in the response body (acceptance 5)', function () {
        $response = loginAs($this, $this->admin);

        $names = array_map(fn ($c) => $c->getName(), $response->headers->getCookies());
        $session = $response->getCookie(config('session.cookie'), false);

        expect($session->isHttpOnly())->toBeTrue()
            ->and($names)->toContain('frabrilike_session')
            ->and($response->getContent())->not->toContain(Database\Factories\UserFactory::PASSWORD);
    });

    it('changes the session id at login and keeps the session in the database (fixation defence, test 13)', function () {
        $this->useDatabaseSessions();

        $before = $this->get('/admin/login')->getCookie(config('session.cookie'));
        $this->forgetGuards();
        $after = $this->withCookie(config('session.cookie'), $before->getValue())
            ->post('/admin/login', ['user_identifier' => $this->admin->user_identifier, 'password' => Database\Factories\UserFactory::PASSWORD])
            ->getCookie(config('session.cookie'));

        expect($after->getValue())->not->toBe($before->getValue())
            ->and($this->sessionRowsFor($this->admin->id))->toBe(1);
    });

    it('redirects an already signed-in member away from the login page', function () {
        $this->asStaff($this->admin)->get('/admin/login')->assertRedirect('/admin');
    });
});

describe('forced password change (acceptance 6)', function () {
    beforeEach(function () {
        $this->manager->forceFill(['must_change_password' => true])->save();
    });

    it('redirects every other page to the change form, and JSON callers get 403 PASSWORD_CHANGE_REQUIRED', function () {
        $this->asStaff($this->manager)->get('/admin')->assertRedirect('/admin/change-password');
        $this->asStaff($this->manager)->get('/admin/audit-logs')->assertRedirect('/admin/change-password');
        $this->asStaff($this->manager)->getJson('/admin/me')->assertForbidden()->assertJsonPath('error.code', 'PASSWORD_CHANGE_REQUIRED');
        $this->asStaff($this->manager)->get('/admin/change-password')->assertOk()->assertSee('must choose a new password');
    });

    it('clears the flag with a valid new password and opens the back office', function () {
        $new = 'Brand-New-Password-9';

        $this->asStaff($this->manager)->post('/admin/change-password', [
            'current_password' => Database\Factories\UserFactory::PASSWORD, 'new_password' => $new, 'new_password_confirmation' => $new,
        ])->assertRedirect('/admin');

        expect($this->manager->fresh()->must_change_password)->toBeFalse()
            ->and(Hash::check($new, $this->manager->fresh()->password_hash))->toBeTrue();
        $this->asStaff($this->manager->fresh())->get('/admin')->assertOk();
        expect(AuditLog::query()->where('action', 'password_changed')->where('entity_id', $this->manager->id)->exists())->toBeTrue();
    });

    it('rejects a wrong current password, a weak or unconfirmed new one, and a reused one', function (array $input, string $field) {
        $this->asStaff($this->manager)->post('/admin/change-password', $input)->assertSessionHasErrors($field);
        expect($this->manager->fresh()->must_change_password)->toBeTrue();
    })->with(function () {
        $current = Database\Factories\UserFactory::PASSWORD;

        return [
            'wrong current' => [['current_password' => 'nope-nope-nope-1', 'new_password' => 'Brand-New-Password-9', 'new_password_confirmation' => 'Brand-New-Password-9'], 'current_password'],
            'too short' => [['current_password' => $current, 'new_password' => 'Short1', 'new_password_confirmation' => 'Short1'], 'new_password'],
            'no digit' => [['current_password' => $current, 'new_password' => 'Only-Letters-Here-Long', 'new_password_confirmation' => 'Only-Letters-Here-Long'], 'new_password'],
            'not confirmed' => [['current_password' => $current, 'new_password' => 'Brand-New-Password-9', 'new_password_confirmation' => 'Different-Password-9'], 'new_password'],
            'same as current' => [['current_password' => $current, 'new_password' => $current, 'new_password_confirmation' => $current], 'new_password'],
        ];
    });

    it('ends the account\'s other sessions when the password changes (test 13)', function () {
        DB::table('sessions')->insert(['id' => 'other-device', 'user_id' => $this->manager->id, 'payload' => '', 'last_activity' => time()]);
        $new = 'Brand-New-Password-9';

        $this->asStaff($this->manager)->post('/admin/change-password', [
            'current_password' => Database\Factories\UserFactory::PASSWORD, 'new_password' => $new, 'new_password_confirmation' => $new,
        ]);

        expect(DB::table('sessions')->where('id', 'other-device')->exists())->toBeFalse();
    });
});

describe('guard separation (§2.4, test 11)', function () {
    it('redirects a customer-only session to the back-office login on every /admin route', function () {
        // One request per admin route: the route count has outgrown the 60-a-minute public ceiling, which is not under test here.
        config(['frabrilike.rate_limits.public-ceiling.ip_max' => 100000]);
        $customer = User::factory()->customer()->create();

        $routes = collect(Route::getRoutes()->getRoutes())->filter(fn ($r) => str_starts_with($r->uri(), 'admin') && $r->uri() !== 'admin/login');
        expect($routes->count())->toBeGreaterThan(15);

        foreach ($routes as $route) {
            $uri = preg_replace('/\{[^}]+\}/', (string) $this->manager->id, $route->uri());
            $method = collect($route->methods())->first(fn ($m) => ! in_array($m, ['HEAD'], true));
            $response = $this->actingAs($customer, 'customer')->call($method, '/'.$uri);

            expect($response->isRedirect() && str_ends_with($response->headers->get('Location'), '/admin/login'))->toBeTrue("{$method} /{$uri} was not redirected to the admin login (status {$response->status()})");
        }
    });

    it('answers a JSON caller on an admin route with 401 UNAUTHORIZED when nobody is signed in', function () {
        $this->getJson('/admin/me')->assertUnauthorized();
    });

    it('cannot load a customer account through the admin guard, nor a staff account through the customer guard', function () {
        $customer = User::factory()->customer()->create();

        expect(Auth::guard('admin')->getProvider()->retrieveById($customer->id))->toBeNull()
            ->and(Auth::guard('admin')->getProvider()->retrieveById($this->manager->id))->not->toBeNull()
            ->and(Auth::guard('customer')->getProvider()->retrieveById($this->manager->id))->toBeNull()
            ->and(Auth::guard('customer')->getProvider()->retrieveById($customer->id))->not->toBeNull();
    });

    it('does not let a staff session reach customer routes as a customer', function () {
        $this->asStaff($this->admin)->get('/')->assertOk();
        $this->assertGuest('customer');
    });
});

describe('sessions end when access should end (§11.7, acceptance 19)', function () {
    it('treats the old cookie as signed out after logout', function () {
        $this->useDatabaseSessions();
        $login = loginAs($this, $this->manager);
        $cookie = $login->getCookie(config('session.cookie'))->getValue();

        $this->forgetGuards();
        $this->withCookie(config('session.cookie'), $cookie)->get('/admin')->assertOk();

        $this->forgetGuards();
        $logout = $this->withCookie(config('session.cookie'), $cookie)->post('/admin/logout');
        $logout->assertRedirect('/admin/login');

        $this->forgetGuards();
        $this->withCookie(config('session.cookie'), $cookie)->get('/admin')->assertRedirect('/admin/login');
        expect($this->sessionRowsFor($this->manager->id))->toBe(0);
    });

    it('signs a Manager out at once when an Admin deactivates them, even with a valid cookie', function () {
        $this->useDatabaseSessions();
        $cookie = loginAs($this, $this->manager)->getCookie(config('session.cookie'))->getValue();
        $this->forgetGuards();

        $this->manager->forceFill(['is_active' => false])->save();

        $this->withCookie(config('session.cookie'), $cookie)->get('/admin')->assertRedirect('/admin/login');
        $this->forgetGuards();
        $this->assertGuest('admin');
    });

    it('signs out a session older than the absolute limit, however recently it was used', function () {
        config(['frabrilike.admin.session_absolute_minutes' => 60]);

        $this->actingAs($this->manager, 'admin')
            ->withSession([StaffSessions::LOGIN_AT_KEY => now()->subMinutes(61)->getTimestamp()])
            ->get('/admin')->assertRedirect('/admin/login');

        $this->forgetGuards();
        $this->actingAs($this->manager, 'admin')
            ->withSession([StaffSessions::LOGIN_AT_KEY => now()->subMinutes(59)->getTimestamp()])
            ->get('/admin')->assertOk();
    });

    it('treats a session with no login time as expired', function () {
        $this->actingAs($this->manager, 'admin')->get('/admin')->assertRedirect('/admin/login');
    });
});

describe('/admin/me and the catalogue', function () {
    it('returns the profile with effective permissions and no secrets (acceptance 10)', function () {
        app(App\Services\Auth\PermissionService::class)->grant($this->manager->id, 'cms.manage', $this->admin->id);

        $response = $this->asStaff($this->manager)->getJson('/admin/me')->assertOk();
        $data = $response->json('data');

        expect($data['role'])->toBe('MANAGER')
            ->and($data['permissions'])->toContain('cms.manage', 'order.confirm', 'courier.select')
            ->and($data['permissions'])->not->toContain('user.manager.create', 'rbac.configure', 'courier.manage')
            ->and(json_encode($data))->not->toContain('password');
    });

    it('serves the catalogue to any signed-in staff member', function () {
        $this->asStaff($this->manager)->getJson('/admin/permissions')->assertOk()->assertJsonCount(47, 'data');
    });
});

it('refuses a state-changing admin request without a CSRF token with 419 (acceptance 18)', function () {
    $this->app->bind(Illuminate\Foundation\Http\Middleware\ValidateCsrfToken::class, EnforcedAdminCsrf::class);

    $this->post('/admin/login', ['user_identifier' => 'a', 'password' => 'b'])->assertStatus(419);
});

class EnforcedAdminCsrf extends Illuminate\Foundation\Http\Middleware\ValidateCsrfToken
{
    protected function runningUnitTests()
    {
        return false;
    }
}
