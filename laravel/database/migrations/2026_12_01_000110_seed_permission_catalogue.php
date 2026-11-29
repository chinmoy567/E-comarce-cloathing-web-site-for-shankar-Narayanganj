<?php

use Database\Seeders\PermissionSeeder;
use Illuminate\Database\Migrations\Migration;

/**
 * Spec 02: the permission catalogue must exist after `php artisan migrate`
 * alone (acceptance 7), so a deploy that forgets --seed still has it. The
 * seeder is an idempotent upsert, so db:seed running it again changes nothing.
 */
return new class extends Migration
{
    public function up(): void
    {
        (new PermissionSeeder)->run();
    }

    public function down(): void
    {
        // The permissions table is dropped by the identity migration's down().
    }
};
