<?php

use Database\Seeders\ShippingZoneSeeder;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Spec 21: the admin-managed shipping zone and rate table (legacy 0018).
 * Rates are append-only: a change is a newer effective_from row, so the amount
 * on a historical order stays explainable. orders.shipping_zone_code (the
 * snapshot) is created with the orders table.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('shipping_zones', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('code', 64);
            $table->string('name', 150);
            $table->boolean('is_default')->default(false);
            // Exactly one default zone: every address then resolves to some zone.
            $table->tinyInteger('default_flag')->nullable()->storedAs('IF(is_default, 1, NULL)');
            $table->integer('sort_order')->default(0);
            $table->dateTime('created_at', 6)->useCurrent();
            $table->dateTime('updated_at', 6)->useCurrent()->useCurrentOnUpdate();

            $table->unique('code', 'shipping_zones_code_key');
            $table->unique('default_flag', 'shipping_zones_single_default_key');
        });

        Schema::create('shipping_zone_districts', function (Blueprint $table) {
            $table->uuid('zone_id');
            $table->string('district', 100);
            $table->boolean('metro_only')->default(false);
            // Matching is case- and space-insensitive (replaces the lower(btrim()) index).
            $table->string('district_key', 120)->storedAs('LOWER(TRIM(district))');

            // One district cannot map to two zones at the same metro specificity.
            $table->unique(['district_key', 'metro_only'], 'shipping_zone_districts_district_metro_key');
            $table->index('zone_id', 'shipping_zone_districts_zone_id_idx');

            $table->foreign('zone_id', 'shipping_zone_districts_zone_fkey')
                ->references('id')->on('shipping_zones')->cascadeOnDelete();
        });

        DB::statement('ALTER TABLE shipping_zone_districts
            ADD CONSTRAINT shipping_zone_districts_district_check CHECK (CHAR_LENGTH(TRIM(district)) > 0)');

        Schema::create('shipping_rates', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('zone_id');
            $table->string('strategy', 32);
            $table->decimal('flat_amount', 12, 2);
            $table->decimal('free_over_amount', 12, 2)->nullable();
            $table->dateTime('effective_from', 6)->useCurrent();
            $table->uuid('created_by')->nullable();
            $table->dateTime('created_at', 6)->useCurrent();

            $table->foreign('zone_id', 'shipping_rates_zone_fkey')->references('id')->on('shipping_zones');
            $table->foreign('created_by', 'shipping_rates_created_by_fkey')->references('id')->on('users');
        });

        DB::statement('CREATE INDEX shipping_rates_zone_effective_idx ON shipping_rates (zone_id, effective_from DESC)');
        DB::statement("ALTER TABLE shipping_rates
            ADD CONSTRAINT shipping_rates_strategy_check CHECK (strategy COLLATE utf8mb4_bin IN ('FLAT','FREE','FREE_OVER_THRESHOLD')),
            ADD CONSTRAINT shipping_rates_flat_amount_check CHECK (flat_amount >= 0),
            ADD CONSTRAINT shipping_rates_free_over_check CHECK (free_over_amount IS NULL OR free_over_amount >= 0),
            ADD CONSTRAINT shipping_rates_threshold_check CHECK ((strategy COLLATE utf8mb4_bin = 'FREE_OVER_THRESHOLD') = (free_over_amount IS NOT NULL))");

        // Districts that fell through to the default zone, so a misspelling is a
        // visible data problem rather than a silent undercharge.
        Schema::create('shipping_unmatched_districts', function (Blueprint $table) {
            $table->string('district_key', 120)->primary();
            $table->string('district_text', 150);
            $table->unsignedInteger('occurrences')->default(1);
            $table->dateTime('first_seen_at', 6)->useCurrent();
            $table->dateTime('last_seen_at', 6)->useCurrent();
        });

        // The zones must exist after `migrate` alone, as in the legacy migration.
        (new ShippingZoneSeeder)->run();
    }

    public function down(): void
    {
        Schema::dropIfExists('shipping_unmatched_districts');
        Schema::dropIfExists('shipping_rates');
        Schema::dropIfExists('shipping_zone_districts');
        Schema::dropIfExists('shipping_zones');
    }
};
