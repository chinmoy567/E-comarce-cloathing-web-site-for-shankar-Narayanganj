<?php

namespace Database\Seeders;

use App\Enums\ActorType;
use App\Enums\UserRole;
use App\Rules\StrongPassword;
use App\Services\Audit\AuditLogger;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Creates the one protected system Admin (06-rbac §5.12.1 to §5.12.3, spec 03).
 *
 * Run on the server with: php artisan db:seed --class=SystemAdminSeeder --force
 * It reads SEED_ADMIN_USER_ID and SEED_ADMIN_PASSWORD from .env (never from a
 * tracked file). It is safe to run more than once, or at the same time from two
 * shells: INSERT IGNORE against the unique system_admin_flag column can never
 * produce a second Admin. The password is hashed, never logged or printed.
 */
class SystemAdminSeeder extends Seeder
{
    public function run(): void
    {
        $userId = config('frabrilike.seed_admin.user_id');
        $password = config('frabrilike.seed_admin.password');

        if (! is_string($userId) || $userId === '' || ! is_string($password) || $password === '') {
            throw new RuntimeException('SEED_ADMIN_USER_ID and SEED_ADMIN_PASSWORD must both be set.');
        }
        if (! StrongPassword::passes($password)) {
            throw new RuntimeException('SEED_ADMIN_PASSWORD does not meet the password policy: '.StrongPassword::message());
        }

        $created = DB::table('users')->insertOrIgnore([
            'id' => (string) Str::orderedUuid(),
            'role' => UserRole::ADMIN->value,
            'user_identifier' => $userId,
            'password_hash' => Hash::make($password),
            'is_system_admin' => 1,
            // The password was handed over out of band, so it is replaced at first login (02-customer §2.7).
            'must_change_password' => 1,
        ]) === 1;

        if (! $created) {
            $this->message('System admin already exists; no changes made.');

            return;
        }

        app(AuditLogger::class)->append([
            'entity_type' => 'user',
            'entity_id' => DB::table('users')->where('is_system_admin', 1)->value('id'),
            'action' => 'admin_seeded',
            'actor_type' => ActorType::SYSTEM,
        ]);
        $this->message('System admin created.');
    }

    private function message(string $text): void
    {
        if (isset($this->command)) {
            $this->command->info($text);
        }
    }
}
