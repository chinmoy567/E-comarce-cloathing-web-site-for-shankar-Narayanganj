<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Bangladesh administrative geography (divisions, districts, upazilas/thanas) and
 * the structured geography ids on customers. Mirrors the legacy
 * geography_and_courier_mapping.sql (courier_location_mappings lives with the
 * courier tables). Rows come from GeographySeeder, never from this file.
 *
 * The composite unique keys (id, division_id) / (id, district_id) are the
 * targets of composite FKs, so the database itself refuses a district that does
 * not belong to the division it claims ("Chattogram -> Dhaka").
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('geo_divisions', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('pcode', 16);
            $table->string('name', 100);
            $table->dateTime('created_at', 6)->useCurrent();
            $table->dateTime('updated_at', 6)->useCurrent()->useCurrentOnUpdate();

            $table->unique('pcode', 'geo_divisions_pcode_key');
            $table->unique('name', 'geo_divisions_name_key');
        });

        DB::statement("ALTER TABLE geo_divisions
            ADD CONSTRAINT geo_divisions_pcode_format CHECK (pcode COLLATE utf8mb4_bin REGEXP '^BD[0-9]{2}$'),
            ADD CONSTRAINT geo_divisions_name_not_blank CHECK (TRIM(name) <> '')");

        Schema::create('geo_districts', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('pcode', 16);
            $table->string('name', 100);
            $table->uuid('division_id');
            $table->dateTime('created_at', 6)->useCurrent();
            $table->dateTime('updated_at', 6)->useCurrent()->useCurrentOnUpdate();

            $table->unique('pcode', 'geo_districts_pcode_key');
            // District names are unique only inside one division.
            $table->unique(['division_id', 'name'], 'geo_districts_division_name_key');
            $table->unique(['id', 'division_id'], 'geo_districts_id_division_key');
            $table->index('division_id', 'geo_districts_division_id_idx');

            $table->foreign('division_id', 'geo_districts_division_id_fkey')
                ->references('id')->on('geo_divisions')->restrictOnDelete();
        });

        DB::statement("ALTER TABLE geo_districts
            ADD CONSTRAINT geo_districts_pcode_format CHECK (pcode COLLATE utf8mb4_bin REGEXP '^BD[0-9]{4}$'),
            ADD CONSTRAINT geo_districts_name_not_blank CHECK (TRIM(name) <> '')");

        // Upazilas and metropolitan thanas share one level (area_unit_type tells them apart).
        Schema::create('geo_upazilas', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('pcode', 16);
            $table->string('name', 100);
            $table->uuid('district_id');
            // Denormalized parent: the composite FK proves (district, division) is a real pair.
            $table->uuid('division_id');
            $table->dateTime('created_at', 6)->useCurrent();
            $table->dateTime('updated_at', 6)->useCurrent()->useCurrentOnUpdate();

            $table->unique('pcode', 'geo_upazilas_pcode_key');
            $table->unique(['district_id', 'name'], 'geo_upazilas_district_name_key');
            $table->unique(['id', 'district_id'], 'geo_upazilas_id_district_key');
            $table->index('district_id', 'geo_upazilas_district_id_idx');

            $table->foreign(['district_id', 'division_id'], 'geo_upazilas_district_division_fkey')
                ->references(['id', 'division_id'])->on('geo_districts')->restrictOnDelete();
        });

        DB::statement("ALTER TABLE geo_upazilas
            ADD CONSTRAINT geo_upazilas_pcode_format CHECK (pcode COLLATE utf8mb4_bin REGEXP '^BD[0-9]{8}$'),
            ADD CONSTRAINT geo_upazilas_name_not_blank CHECK (TRIM(name) <> '')");

        // Added beside the text address columns, which stay authoritative until every
        // row is backfilled. union_ward_id is reserved for a future official ADM4 source
        // (none exists), so it has no FK.
        Schema::table('customers', function (Blueprint $table) {
            $table->uuid('division_id')->nullable()->after('postal_code');
            $table->uuid('district_id')->nullable()->after('division_id');
            $table->uuid('upazila_id')->nullable()->after('district_id');
            $table->uuid('union_ward_id')->nullable()->after('upazila_id');

            $table->index('upazila_id', 'customers_upazila_id_idx');

            $table->foreign('division_id', 'customers_division_id_fkey')
                ->references('id')->on('geo_divisions')->restrictOnDelete();
            $table->foreign(['district_id', 'division_id'], 'customers_district_division_fkey')
                ->references(['id', 'division_id'])->on('geo_districts')->restrictOnDelete();
            $table->foreign(['upazila_id', 'district_id'], 'customers_upazila_district_fkey')
                ->references(['id', 'district_id'])->on('geo_upazilas')->restrictOnDelete();
        });

        // Filled top-down only: an upazila can never be stored without its district.
        // The FKs are RESTRICT, so MySQL allows a CHECK on their columns.
        DB::statement('ALTER TABLE customers
            ADD CONSTRAINT customers_geography_chain CHECK (
                (division_id IS NULL AND district_id IS NULL AND upazila_id IS NULL)
                OR (division_id IS NOT NULL AND district_id IS NULL AND upazila_id IS NULL)
                OR (division_id IS NOT NULL AND district_id IS NOT NULL AND upazila_id IS NULL)
                OR (division_id IS NOT NULL AND district_id IS NOT NULL AND upazila_id IS NOT NULL)
            )');
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE customers DROP CHECK customers_geography_chain');
        Schema::table('customers', function (Blueprint $table) {
            $table->dropForeign('customers_upazila_district_fkey');
            $table->dropForeign('customers_district_division_fkey');
            $table->dropForeign('customers_division_id_fkey');
            $table->dropIndex('customers_upazila_id_idx');
            $table->dropColumn(['division_id', 'district_id', 'upazila_id', 'union_ward_id']);
        });
        Schema::dropIfExists('geo_upazilas');
        Schema::dropIfExists('geo_districts');
        Schema::dropIfExists('geo_divisions');
    }
};
