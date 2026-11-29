<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    /**
     * Reference data only. Every seeder must be idempotent (safe to run twice).
     * Couriers, geography and the system admin are added by later specs.
     */
    public function run(): void
    {
        $this->call(PermissionSeeder::class);
    }
}
