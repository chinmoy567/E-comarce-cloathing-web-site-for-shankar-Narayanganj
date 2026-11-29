<?php

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// Spec 01, tests required #8. No RefreshDatabase: migrate:fresh issues DDL.

it('creates the framework and application tables with migrate:fresh on MySQL', function () {
    expect(Artisan::call('migrate:fresh', ['--force' => true]))->toBe(0);

    $tables = ['migrations', 'cache', 'cache_locks', 'sessions', 'jobs', 'job_batches', 'failed_jobs',
        // Spec 02 identity tables.
        'customers', 'users', 'permissions', 'user_permissions', 'audit_logs',
        // Step 3: the rest of the final schema (the full column list is checked by
        // spec-23-conversion/SchemaParityTest).
        'geo_divisions', 'geo_districts', 'geo_upazilas', 'categories', 'products', 'product_attributes',
        'product_attribute_values', 'product_variants', 'product_variant_values', 'product_images',
        'storage_objects', 'one_time_codes', 'email_verification_tokens', 'carts', 'cart_items', 'wishlist_items',
        'coupons', 'coupon_products', 'coupon_categories', 'shipping_zones', 'shipping_zone_districts',
        'shipping_rates', 'shipping_unmatched_districts', 'orders', 'order_items', 'coupon_usages',
        'order_status_history', 'couriers', 'courier_location_mappings', 'shipments', 'courier_requests',
        'shipment_sync_events', 'courier_webhook_deliveries', 'customer_risk_checks', 'campaigns',
        'homepage_sections', 'homepage_section_products', 'homepage_section_categories', 'campaign_products',
        'campaign_categories', 'meta_pixels', 'meta_event_log', 'report_daily_sales', 'report_exports'];
    foreach ($tables as $table) {
        expect(Schema::hasTable($table))->toBeTrue("missing table {$table}");
    }
});

it('applies each migration once when migrate runs twice', function () {
    Artisan::call('migrate:fresh', ['--force' => true]);
    $count = DB::table('migrations')->count();

    expect(Artisan::call('migrate', ['--force' => true]))->toBe(0)
        ->and(Artisan::output())->toContain('Nothing to migrate')
        ->and(DB::table('migrations')->count())->toBe($count);
});

it('uses InnoDB, utf8mb4_unicode_ci and a UTC session time zone', function () {
    Artisan::call('migrate:fresh', ['--force' => true]);

    $tables = DB::select(
        'SELECT table_name AS name, engine AS engine_name, table_collation AS collation_name FROM information_schema.tables WHERE table_schema = DATABASE()'
    );
    foreach ($tables as $table) {
        expect($table->engine_name)->toBe('InnoDB')
            ->and($table->collation_name)->toBe('utf8mb4_unicode_ci');
    }

    expect(DB::selectOne('SELECT @@session.time_zone AS tz')->tz)->toBe('+00:00');
});
