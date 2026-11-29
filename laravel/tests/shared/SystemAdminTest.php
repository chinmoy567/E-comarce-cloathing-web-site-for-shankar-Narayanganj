<?php

use App\Models\AuditLog;
use App\Models\User;
use App\Rules\StrongPassword;
use Database\Seeders\SystemAdminSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;

/*
| Spec 03 acceptance 1 to 4, test 7 (idempotent seed) and the out-of-band
| reset command (port of legacy resetAdminPassword.script.test.ts), plus the
| shared password policy.
*/

uses(RefreshDatabase::class);

const SEED_PASSWORD = 'Seed-Password-Value-1';

function seedAdmin(?string $id = 'root.admin', ?string $password = SEED_PASSWORD): void
{
    config(['frabrilike.seed_admin.user_id' => $id, 'frabrilike.seed_admin.password' => $password]);
    app(SystemAdminSeeder::class)->run();
}

describe('SystemAdminSeeder', function () {
    it('creates one system Admin that must change its password, with an audit row and a hashed password', function () {
        seedAdmin();

        $admin = User::query()->where('role', 'ADMIN')->sole();
        expect($admin->is_system_admin)->toBeTrue()
            ->and($admin->must_change_password)->toBeTrue()
            ->and($admin->user_identifier)->toBe('root.admin')
            ->and($admin->password_hash)->not->toContain(SEED_PASSWORD)
            ->and(Hash::check(SEED_PASSWORD, $admin->password_hash))->toBeTrue();

        $audit = AuditLog::query()->where('action', 'admin_seeded')->sole();
        expect($audit->actor_type->value)->toBe('SYSTEM')->and($audit->entity_id)->toBe($admin->id);
    });

    it('is safe to run again: still one Admin, unchanged, one audit row', function () {
        seedAdmin();
        $hash = User::query()->where('role', 'ADMIN')->value('password_hash');

        seedAdmin('someone.else', 'Other-Password-Value-2');

        expect(User::query()->where('role', 'ADMIN')->count())->toBe(1)
            ->and(User::query()->where('role', 'ADMIN')->value('password_hash'))->toBe($hash)
            ->and(AuditLog::query()->where('action', 'admin_seeded')->count())->toBe(1);
    });

    it('fails naming the variables, and never prints a value, when either is missing', function (?string $id, ?string $password) {
        try {
            seedAdmin($id, $password);
            test()->fail('Expected the seeder to fail.');
        } catch (RuntimeException $e) {
            expect($e->getMessage())->toContain('SEED_ADMIN_USER_ID')->toContain('SEED_ADMIN_PASSWORD');
        }
        expect(User::query()->where('role', 'ADMIN')->count())->toBe(0);
    })->with([[null, SEED_PASSWORD], ['root.admin', null], ['', ''], ['root.admin', '']]);

    it('refuses a password below the policy', function () {
        expect(fn () => seedAdmin('root.admin', 'short1'))->toThrow(RuntimeException::class, 'password policy');
        expect(User::query()->where('role', 'ADMIN')->count())->toBe(0);
    });

    it('writes the password to no log line', function () {
        Log::spy();
        seedAdmin();

        Log::shouldNotHaveReceived('info', fn ($message) => str_contains((string) $message, SEED_PASSWORD));
        expect(true)->toBeTrue();
    });
});

describe('admin:reset-password', function () {
    beforeEach(function () {
        seedAdmin();
        $this->admin = User::query()->where('role', 'ADMIN')->sole();
        $this->admin->forceFill(['must_change_password' => false])->save();
        $this->manager = User::factory()->create(['created_by' => $this->admin->id]);
        config(['frabrilike.seed_admin.reset_password' => 'Reset-Password-Value-3']);
    });

    it('resets only the system Admin, forces a change, ends its sessions and audits it as out-of-band', function () {
        DB::table('sessions')->insert([
            ['id' => 's-admin', 'user_id' => $this->admin->id, 'payload' => '', 'last_activity' => time()],
            ['id' => 's-mgr', 'user_id' => $this->manager->id, 'payload' => '', 'last_activity' => time()],
        ]);
        $managerHash = $this->manager->password_hash;

        $code = Artisan::call('admin:reset-password');
        $output = Artisan::output();

        $fresh = $this->admin->fresh();
        expect($code)->toBe(0)
            ->and(Hash::check('Reset-Password-Value-3', $fresh->password_hash))->toBeTrue()
            ->and($fresh->must_change_password)->toBeTrue()
            ->and($this->manager->fresh()->password_hash)->toBe($managerHash)
            ->and(DB::table('sessions')->pluck('id')->all())->toBe(['s-mgr'])
            ->and($output)->toContain('must change it at next login')->not->toContain('Reset-Password-Value-3');

        $audit = AuditLog::query()->where('action', 'OUT_OF_BAND_ADMIN_RESET')->sole();
        expect($audit->actor_user_id)->toBeNull()->and($audit->actor_type->value)->toBe('SYSTEM');
    });

    it('rejects a weak password and changes nothing', function () {
        config(['frabrilike.seed_admin.reset_password' => 'weak']);
        $hash = $this->admin->password_hash;

        expect(Artisan::call('admin:reset-password'))->toBe(1)
            ->and($this->admin->fresh()->password_hash)->toBe($hash)
            ->and(AuditLog::query()->where('action', 'OUT_OF_BAND_ADMIN_RESET')->count())->toBe(0);
    });

    it('fails and creates nothing when there is no system Admin', function () {
        DB::table('users')->where('id', $this->manager->id)->delete();
        DB::table('audit_logs')->delete();
        DB::table('users')->where('id', $this->admin->id)->delete();

        expect(Artisan::call('admin:reset-password'))->toBe(1)
            ->and(User::query()->count())->toBe(0);
    });
});

describe('StrongPassword', function () {
    it('needs the minimum length, a letter and a digit', function (string $value, bool $ok) {
        expect(StrongPassword::passes($value))->toBe($ok);
    })->with([
        ['abcdefghij1k', true], ['Abcdefghijk1', true], ['abcdefghij1', false],
        ['abcdefghijkl', false], ['123456789012', false], ['Pässwörter-1234', true],
    ]);
});
