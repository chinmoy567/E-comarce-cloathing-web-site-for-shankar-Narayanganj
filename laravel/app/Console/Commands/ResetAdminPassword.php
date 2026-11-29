<?php

namespace App\Console\Commands;

use App\Enums\ActorType;
use App\Models\User;
use App\Rules\StrongPassword;
use App\Services\Audit\AuditLogger;
use App\Services\Auth\StaffSessions;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

/**
 * Out-of-band recovery for the seeded system Admin (spec 03, open question 4).
 *
 * Deliberately a server-shell command and not a web page: only someone with SSH
 * access (who already holds .env and the database login) can run it. It changes
 * the password of the is_system_admin account only, so it can never touch a
 * Manager, create an account or change a role. The new password comes from a
 * hidden prompt (or ADMIN_RESET_PASSWORD) and is never printed or logged.
 */
class ResetAdminPassword extends Command
{
    protected $signature = 'admin:reset-password';

    protected $description = 'Reset the system Admin password from the server shell (the account must change it at next login)';

    public function handle(AuditLogger $audit, StaffSessions $sessions): int
    {
        $admin = User::query()->where('is_system_admin', true)->first();
        if ($admin === null) {
            $this->error('There is no system Admin. Run the SystemAdminSeeder first.');

            return self::FAILURE;
        }

        $password = config('frabrilike.seed_admin.reset_password') ?: $this->secret('New system Admin password');
        if (! is_string($password) || ! StrongPassword::passes($password)) {
            $this->error(StrongPassword::message());

            return self::FAILURE;
        }

        DB::transaction(function () use ($admin, $password, $audit, $sessions) {
            User::query()->where('is_system_admin', true)->update([
                'password_hash' => Hash::make($password),
                'must_change_password' => true,
            ]);

            // The old password may be compromised: end every session of this account.
            $sessions->revokeAll($admin->id);

            // A distinct action, so this is never mistaken for an in-app password change.
            $audit->append([
                'entity_type' => 'user',
                'entity_id' => $admin->id,
                'action' => 'OUT_OF_BAND_ADMIN_RESET',
                'actor_user_id' => null,
                'actor_type' => ActorType::SYSTEM,
            ]);
        });

        $this->info('System admin password reset; the account must change it at next login.');

        return self::SUCCESS;
    }
}
