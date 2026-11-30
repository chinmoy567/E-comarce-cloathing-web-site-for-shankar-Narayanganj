<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    /**
     * Reference data only. Every seeder must be idempotent (safe to run twice).
     * The permission catalogue, couriers and shipping zones are also seeded by
     * their migrations, so `migrate` alone has them; geography is loaded only
     * here, because the dataset is re-published upstream. The system admin is
     * added by spec 03.
     */
    public function run(): void
    {
        $this->call([
            PermissionSeeder::class,
            GeographySeeder::class,
            CourierSeeder::class,
            ShippingZoneSeeder::class,
            HomepageSeeder::class,
        ]);
    }
}
