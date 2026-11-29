<?php

use App\Models\AuditLog;
use App\Models\User;
use App\Services\Auth\LoginThrottle;
use App\Support\RateLimits;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Tests\Support\StaffHelpers;

/*
| Spec 04 acceptance 1-9, 17 and tests 1-8, 13 (11-security-hardening §11.2/§11.3):
| composite keys, one generic 429 with Retry-After, rejection logging, env-driven limits.
*/

uses(RefreshDatabase::class, StaffHelpers::class);

function loginAttempt(object $test, string $identifier, string $ip = '10.0.0.1')
{
    return $test->withServerVariables(['REMOTE_ADDR' => $ip])
        ->post('/admin/login', ['user_identifier' => $identifier, 'password' => 'wrong-Password-1']);
}

beforeEach(function () {
    config(['frabrilike.rate_limits.admin-login.max' => 5, 'frabrilike.rate_limits.admin-login.ip_max' => 8]);
    $this->admin = User::factory()->admin()->create(['must_change_password' => false]);
});

describe('admin-login limiter', function () {
    it('lets attempts under the limit through and returns 429 with Retry-After on the sixth (acceptance 1)', function () {
        foreach (range(1, 5) as $i) {
            loginAttempt($this, $this->admin->user_identifier)->assertRedirect();
        }

        loginAttempt($this, $this->admin->user_identifier)
            ->assertStatus(429)
            ->assertHeader('Retry-After', '900');
    });

    it('answers identically for an existing and a made-up User ID (acceptance 2, test 3)', function () {
        $bodies = [];
        foreach ([$this->admin->user_identifier, 'nobody.here'] as $identifier) {
            foreach (range(1, 5) as $i) {
                loginAttempt($this, $identifier, '10.0.1.'.crc32($identifier) % 200);
            }
            $response = loginAttempt($this, $identifier, '10.0.1.'.crc32($identifier) % 200);
            $response->assertStatus(429);
            $bodies[] = preg_replace(['/name="_token" value="[^"]+"/', '/name="csrf-token" content="[^"]+"/'], '', $response->getContent());
            expect($response->getContent())->not->toContain('nobody.here');
        }

        expect($bodies[0])->toBe($bodies[1]);
    });

    it('answers a JSON caller with the RATE_LIMITED envelope', function () {
        foreach (range(1, 5) as $i) {
            $this->postJson('/admin/login', ['user_identifier' => 'someone', 'password' => 'x']);
        }

        $this->postJson('/admin/login', ['user_identifier' => 'someone', 'password' => 'x'])
            ->assertStatus(429)
            ->assertHeader('Retry-After')
            ->assertJsonPath('error.code', 'RATE_LIMITED')
            ->assertJsonMissingPath('error.details');
    });

    it('keeps the identifier budget when the attacker rotates IPs (acceptance 3, test 2)', function () {
        foreach (range(1, 5) as $i) {
            loginAttempt($this, 'victim.account', "10.0.2.{$i}");
        }

        loginAttempt($this, 'victim.account', '10.0.2.99')->assertStatus(429);
    });

    it('bounds one IP that cycles identifiers, without locking the same names elsewhere (acceptance 4, test 2)', function () {
        foreach (range(1, 8) as $i) {
            loginAttempt($this, "cycled.{$i}", '10.0.3.1')->assertRedirect();
        }

        loginAttempt($this, 'fresh.person', '10.0.3.1')->assertStatus(429);
        // The identifier that was refused only because of the IP is not locked elsewhere.
        loginAttempt($this, 'fresh.person', '10.0.3.2')->assertRedirect();
    });

    it('does not lock a second user behind the same IP because of another account (test 2)', function () {
        foreach (range(1, 5) as $i) {
            loginAttempt($this, 'noisy.account', '10.0.4.1');
        }
        loginAttempt($this, 'noisy.account', '10.0.4.1')->assertStatus(429);

        loginAttempt($this, 'quiet.account', '10.0.4.1')->assertRedirect();
    });

    it('treats case and spacing variants as one identifier', function () {
        foreach (['Victim', 'VICTIM', 'victim', ' victim', 'Victim ', 'vICTIM'] as $i => $variant) {
            $response = loginAttempt($this, $variant, '10.0.5.'.$i);
            $i < 5 ? $response->assertRedirect() : $response->assertStatus(429);
        }
    });

    it('performs no write other than the rejection audit row once limited (acceptance 17, test 8)', function () {
        foreach (range(1, 5) as $i) {
            loginAttempt($this, $this->admin->user_identifier);
        }
        $users = DB::table('users')->count();
        $failures = AuditLog::query()->where('action', 'auth_failure')->count();

        loginAttempt($this, $this->admin->user_identifier)->assertStatus(429);

        expect(DB::table('users')->count())->toBe($users)
            ->and(AuditLog::query()->where('action', 'auth_failure')->count())->toBe($failures)
            ->and(AuditLog::query()->where('action', 'rate_limit_rejected')->count())->toBe(1);
    });

    it('shows the form with the single message and a countdown, never the raw error', function () {
        foreach (range(1, 5) as $i) {
            loginAttempt($this, 'someone');
        }

        $this->withServerVariables(['REMOTE_ADDR' => '10.0.1.1'])
            ->post('/admin/login', ['user_identifier' => 'someone', 'password' => 'x'])
            ->assertStatus(429)
            ->assertSee('Too many attempts. Please wait a few minutes and try again.')
            ->assertSee('data-retry-after="900"', false)
            ->assertSee('name="user_identifier"', false);
    });

    it('clears the account budget after a successful sign-in', function () {
        foreach (range(1, 3) as $i) {
            loginAttempt($this, $this->admin->user_identifier);
        }

        $this->post('/admin/login', ['user_identifier' => $this->admin->user_identifier, 'password' => Database\Factories\UserFactory::PASSWORD])
            ->assertRedirect('/admin');
        auth('admin')->logout();

        foreach (range(1, 5) as $i) {
            loginAttempt($this, $this->admin->user_identifier, '10.0.8.8')->assertRedirect();
        }
    });
});

describe('back-off', function () {
    it('doubles the lockout for each consecutive exhaustion (spec 04 assumption 3)', function () {
        $throttle = app(LoginThrottle::class);
        $keys = ['id:abc' => md5('x')];

        expect($throttle->escalate('admin-login', $keys, 900))->toBe(900)
            ->and($throttle->escalate('admin-login', $keys, 900))->toBe(1800)
            ->and($throttle->escalate('admin-login', $keys, 900))->toBe(3600)
            ->and($throttle->escalate('admin-login', $keys, 900))->toBe(3600); // capped at RL_BACKOFF_MAX_MINUTES
    });

    it('keeps refusing during a lockout even after the counter window would have reset', function () {
        foreach (range(1, 5) as $i) {
            loginAttempt($this, 'locked.out');
        }
        loginAttempt($this, 'locked.out')->assertStatus(429);

        // The counters expire, the lockout (set at the sixth attempt) is still running.
        RateLimiter::clear(md5('admin-login'.'id:locked.out'));
        $this->travel(10)->minutes();

        loginAttempt($this, 'locked.out')->assertStatus(429);

        $this->travel(16)->minutes();
        loginAttempt($this, 'locked.out')->assertRedirect();
    });

    it('locks only the budget that was exceeded', function () {
        foreach (range(1, 8) as $i) {
            loginAttempt($this, "other.{$i}", '10.0.9.1');
        }
        loginAttempt($this, 'innocent', '10.0.9.1')->assertStatus(429);

        expect(app(LoginThrottle::class)->remaining('admin-login', ['id:innocent' => 'x']))->toBe(0);
    });
});

describe('rejection log', function () {
    it('appends a security event with the limiter, ip and endpoint, and the identifier only as a hash (acceptance 5, test 5)', function () {
        foreach (range(1, 5) as $i) {
            loginAttempt($this, 'logged.person', '10.0.6.6');
        }
        loginAttempt($this, 'logged.person', '10.0.6.6')->assertStatus(429);

        $event = AuditLog::query()->securityEvents()->where('action', 'rate_limit_rejected')->firstOrFail();

        expect($event->new_value)->toMatchArray(['limiter' => 'admin-login', 'ip' => '10.0.6.6', 'endpoint' => 'POST admin/login'])
            ->and($event->new_value['identifierHash'])->toBe(RateLimits::hashIdentifier('logged.person'))
            ->and(json_encode($event->toArray()))->not->toContain('logged.person');
    });

    it('still answers 429 when the audit log cannot be written', function () {
        foreach (range(1, 5) as $i) {
            loginAttempt($this, 'broken.log');
        }
        DB::statement('RENAME TABLE audit_logs TO audit_logs_gone');

        try {
            loginAttempt($this, 'broken.log')->assertStatus(429);
        } finally {
            DB::statement('RENAME TABLE audit_logs_gone TO audit_logs');
        }
    });
});

describe('ceilings', function () {
    it('returns 429 once one IP exceeds the public ceiling, also on a path that matches no route (acceptance 6)', function () {
        config(['frabrilike.rate_limits.public-ceiling.ip_max' => 5]);

        foreach (range(1, 5) as $i) {
            $this->get('/definitely/not/a/route')->assertNotFound();
        }

        $this->get('/definitely/not/a/route')->assertStatus(429)->assertHeader('Retry-After');
        $this->getJson('/api/health')->assertStatus(429);
    });

    it('lets a different IP through while another is limited', function () {
        config(['frabrilike.rate_limits.public-ceiling.ip_max' => 2]);
        foreach (range(1, 3) as $i) {
            $this->withServerVariables(['REMOTE_ADDR' => '10.1.0.1'])->get('/');
        }

        $this->withServerVariables(['REMOTE_ADDR' => '10.1.0.2'])->get('/')->assertOk();
    });

    it('limits one authenticated user to the auth ceiling and not another user (acceptance 7)', function () {
        config(['frabrilike.rate_limits.auth-ceiling.max' => 4]);
        $other = User::factory()->create(['created_by' => $this->admin->id, 'must_change_password' => false]);

        foreach (range(1, 4) as $i) {
            $this->asStaff($this->admin)->getJson('/admin/me')->assertOk();
        }

        $this->asStaff($this->admin)->getJson('/admin/me')->assertStatus(429)->assertJsonPath('error.code', 'RATE_LIMITED');
        $this->forgetGuards();
        $this->asStaff($other)->getJson('/admin/me')->assertOk();
    });

    it('logs a flood of ceiling rejections once a minute per source, not once per request', function () {
        config(['frabrilike.rate_limits.public-ceiling.ip_max' => 1]);
        foreach (range(1, 6) as $i) {
            $this->get('/nowhere');
        }

        expect(AuditLog::query()->where('action', 'rate_limit_rejected')->count())->toBe(1);
    });
});

describe('configuration', function () {
    it('changes the enforced threshold when the config value changes, with no code edit (acceptance 9, test 6)', function () {
        config(['frabrilike.rate_limits.admin-login.max' => 2]);
        loginAttempt($this, 'tuned', '10.0.7.1')->assertRedirect();
        loginAttempt($this, 'tuned', '10.0.7.1')->assertRedirect();
        loginAttempt($this, 'tuned', '10.0.7.1')->assertStatus(429);
    });

    it('reads every threshold from an env variable with the documented default (acceptance 9)', function () {
        $source = file_get_contents(config_path('frabrilike.php'));

        foreach (['RL_CUSTOMER_LOGIN_MAX', 'RL_ADMIN_LOGIN_MAX', 'RL_OTP_REQUEST_MAX', 'RL_OTP_VERIFY_MAX', 'RL_REGISTRATION_MAX',
            'RL_GUEST_LOOKUP_MAX', 'RL_TRACK_ORDER_MAX', 'RL_COUPON_VALIDATE_MAX', 'RL_RISK_CHECK_MAX',
            'RL_AUTH_CEILING_MAX', 'RL_PUBLIC_CEILING_MAX'] as $env) {
            expect($source)->toContain($env);
        }

        expect(config('frabrilike.rate_limits.otp-request'))->toMatchArray(['max' => 3, 'minutes' => 15])
            ->and(config('frabrilike.rate_limits.otp-verify.max'))->toBe(5)
            ->and(config('frabrilike.rate_limits.auth-ceiling.max'))->toBe(100)
            ->and(config('frabrilike.rate_limits.public-ceiling.ip_max'))->toBe(60);
    });

    it('registers the named limiters later specs mount, with Track Order independent of guest lookup (test 7)', function () {
        foreach (['customer-login', 'admin-login', 'otp-request', 'otp-verify', 'registration', 'guest-order-lookup',
            'track-order', 'coupon-validate', 'risk-check', 'auth-ceiling', 'public-ceiling'] as $name) {
            expect(RateLimiter::limiter($name))->not->toBeNull($name);
        }

        $request = Request::create('/x', 'POST', ['order_number' => 'ab123']);
        $guest = collect(RateLimiter::limiter('guest-order-lookup')($request))->pluck('key')->all();
        $track = collect(RateLimiter::limiter('track-order')($request))->pluck('key')->all();

        expect($guest)->toContain('id:AB123');
        // Different limiter names give different counters even for the same key.
        expect(md5('guest-order-lookup'.$guest[0]))->not->toBe(md5('track-order'.$guest[0]));
        expect(RateLimits::counterKeys('guest-order-lookup', $request))->not->toBe(RateLimits::counterKeys('track-order', $request));
    });

    it('keys account limiters by the normalized identifier plus IP, and registration by IP only', function () {
        $login = Request::create('/x', 'POST', ['phone' => '+8801712345678']);
        $limits = RateLimiter::limiter('customer-login')($login);

        expect(collect($limits)->pluck('key')->all())->toBe(['id:01712345678', 'ip:127.0.0.1'])
            ->and(collect(RateLimiter::limiter('registration')($login))->pluck('key')->all())->toBe(['ip:127.0.0.1']);
    });

    it('applies the OTP numbers from the customer spec: 3 requests per 15 minutes', function () {
        $limits = RateLimiter::limiter('otp-request')(Request::create('/x', 'POST', ['phone' => '01712345678']));

        expect($limits[0]->maxAttempts)->toBe(3)->and($limits[0]->decaySeconds)->toBe(900);
    });
});

describe('shared store', function () {
    it('counts in the database cache store so every PHP process sees the same counters (test 13)', function () {
        config(['cache.default' => 'database']);
        $first = new \Illuminate\Cache\RateLimiter(Cache::store('database'));
        $first->hit('shared-store-probe', 60);

        expect(DB::table('cache')->where('key', 'like', '%shared-store-probe%')->exists())->toBeTrue();

        // A second store instance (another PHP process) reads the same counter.
        app('cache')->forgetDriver('database');
        $second = new \Illuminate\Cache\RateLimiter(app('cache')->driver('database'));
        expect($second->attempts('shared-store-probe'))->toBe(1);
        $second->clear('shared-store-probe');
    });

    it('logs an error when production runs on the array store (acceptance 8)', function () {
        $log = Mockery::mock();
        Illuminate\Support\Facades\Log::shouldReceive('error')->once()->withArgs(fn ($m) => str_contains($m, 'CACHE_STORE=database'));

        app()->detectEnvironment(fn () => 'production');
        config(['cache.default' => 'array']);
        RateLimits::warnIfUnsafeStore();
    });
});
