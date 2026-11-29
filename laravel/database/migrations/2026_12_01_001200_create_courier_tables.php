<?php

use Database\Seeders\CourierSeeder;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Query\Expression;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Spec 14: the data-driven courier registry (rows, never an enum, §4.9), the
 * courier location mappings, the shipments table (one row per order) and the
 * PII-free audit of every provider call. Final legacy schema: 0006 shipments +
 * 0014 + 0015 sync columns + 0019 + 0026 + 0027 + geography_and_courier_mapping.
 *
 * Courier credentials are never stored here; they live in .env (§4.8).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('couriers', function (Blueprint $table) {
            $table->string('code', 32)->primary();
            $table->string('name', 100);
            $table->string('adapter_key', 64);
            $table->boolean('is_enabled')->default(true);
            $table->boolean('supports_cancel')->default(true);
            $table->boolean('supports_tracking')->default(true);
            // Flipped only once the provider's documentation confirms lookup by our reference.
            $table->boolean('supports_reference_lookup')->default(false);
            $table->text('tracking_url_template')->nullable();
            $table->integer('display_order')->default(0);
            $table->json('config')->default(new Expression('(JSON_OBJECT())'));
            $table->dateTime('created_at', 6)->useCurrent();
            $table->dateTime('updated_at', 6)->useCurrent()->useCurrentOnUpdate();
        });

        DB::statement("ALTER TABLE couriers
            ADD CONSTRAINT couriers_code_format CHECK (code COLLATE utf8mb4_bin REGEXP '^[A-Z][A-Z0-9_]{1,31}$'),
            ADD CONSTRAINT couriers_display_order_nonneg CHECK (display_order >= 0)");

        // Maps internal geography onto each courier's own location ids. One generic
        // table keyed by courier code, so a third courier needs no schema change.
        // geo_id is polymorphic across the three geo tables, so it has no FK; the
        // service checks the row exists for the level. No rows are seeded: the ids
        // must come from each provider's API.
        Schema::create('courier_location_mappings', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('courier_code', 32);
            $table->string('geo_level', 16);
            $table->uuid('geo_id');
            $table->string('courier_location_id', 64);
            $table->string('courier_location_name', 255)->nullable();
            $table->text('source_note')->nullable();
            $table->dateTime('created_at', 6)->useCurrent();
            $table->dateTime('updated_at', 6)->useCurrent()->useCurrentOnUpdate();

            // The adapter's lookup is single-valued; this unique key also serves it.
            $table->unique(['courier_code', 'geo_level', 'geo_id'], 'courier_location_mappings_unique');
        });

        DB::statement("ALTER TABLE courier_location_mappings
            ADD CONSTRAINT courier_location_mappings_geo_level_check CHECK (geo_level COLLATE utf8mb4_bin IN ('DIVISION','DISTRICT','UPAZILA')),
            ADD CONSTRAINT courier_location_mappings_courier_code_format CHECK (courier_code COLLATE utf8mb4_bin REGEXP '^[A-Z][A-Z0-9_]{1,31}$'),
            ADD CONSTRAINT courier_location_mappings_location_id_not_blank CHECK (TRIM(courier_location_id) <> '')");

        // One row per order. Its status moves on its own state machine; only
        // DELIVERED and RETURNED cascade into the order status (§5.21.4, §5.21.6).
        Schema::create('shipments', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('order_id');
            $table->string('shipment_status', 32)->default('NOT_CREATED');
            // Monotonic ordinal of the status, so an out-of-order courier update can be
            // told apart as STALE. Replaces the PostgreSQL trigger (spec 23 §4.4) and is
            // mirrored by ShipmentStatus::ordinal().
            $table->integer('status_sequence')->storedAs("CASE shipment_status
                WHEN 'NOT_CREATED' THEN 0
                WHEN 'CREATING' THEN 1
                WHEN 'CREATION_FAILED' THEN 1
                WHEN 'CREATED' THEN 2
                WHEN 'SHIPPED' THEN 3
                WHEN 'IN_TRANSIT' THEN 4
                WHEN 'OUT_FOR_DELIVERY' THEN 5
                WHEN 'DELIVERY_FAILED' THEN 5
                WHEN 'DELIVERED' THEN 6
                WHEN 'RETURNED' THEN 6
            END");
            $table->string('courier', 32)->nullable();
            // The courier's consignment id (§4.15: one identifier field).
            $table->string('courier_order_id', 100)->nullable();
            $table->text('tracking_url')->nullable();
            $table->decimal('cod_amount', 12, 2)->nullable();
            $table->integer('declared_weight_grams')->nullable();
            $table->text('courier_error')->nullable();
            $table->dateTime('courier_error_at', 6)->nullable();
            $table->string('last_error_courier', 32)->nullable();
            $table->text('return_reason')->nullable();
            // A failed creation without a definite answer: the parcel MAY exist.
            $table->boolean('creation_outcome_unknown')->default(false);
            // When the current CREATING attempt began (stuck-attempt recovery).
            $table->dateTime('creating_started_at', 6)->nullable();
            $table->dateTime('created_with_courier_at', 6)->nullable();
            $table->dateTime('shipped_at', 6)->nullable();
            $table->dateTime('cancelled_with_courier_at', 6)->nullable();
            // When shipment_status last changed (the "parcel not moving" alert).
            $table->dateTime('status_changed_at', 6)->nullable()->useCurrent();
            // Last normalized tracking snapshot, served from cache by Track Order.
            $table->dateTime('last_synced_at', 6)->nullable();
            $table->json('last_events')->nullable();
            $table->dateTime('last_estimated_delivery', 6)->nullable();
            $table->string('last_delivery_area', 255)->nullable();
            // Last sync failure that will not fix itself; cleared by the next good sync.
            $table->text('sync_problem')->nullable();
            $table->dateTime('sync_problem_at', 6)->nullable();
            $table->dateTime('created_at', 6)->useCurrent();
            $table->dateTime('updated_at', 6)->useCurrent()->useCurrentOnUpdate();

            $table->unique('order_id', 'shipments_order_id_key');
            // One consignment belongs to one shipment per courier, so a parcel linked by
            // hand can never be attached to two orders. NULLs do not collide.
            $table->unique(['courier', 'courier_order_id'], 'shipments_courier_order_id_unique');
            // Track Order lookup key (not unique across couriers).
            $table->index('courier_order_id', 'shipments_courier_order_id_idx');
            $table->index(['courier', 'shipment_status'], 'shipments_courier_status_idx');
            // The legacy partial indexes, with the predicate column first (spec 23 §4.2).
            $table->index(['shipment_status', 'creating_started_at'], 'shipments_creating_started_idx');
            $table->index(['shipment_status', 'status_changed_at'], 'shipments_active_status_changed_idx');
            $table->index('sync_problem_at', 'shipments_sync_problem_idx');

            $table->foreign('order_id', 'shipments_order_id_fkey')
                ->references('id')->on('orders')->cascadeOnDelete();
            $table->foreign('courier', 'shipments_courier_fkey')->references('code')->on('couriers');
        });

        DB::statement("ALTER TABLE shipments
            ADD CONSTRAINT shipments_shipment_status_check CHECK (shipment_status COLLATE utf8mb4_bin IN ('NOT_CREATED','CREATING','CREATED','SHIPPED','IN_TRANSIT','OUT_FOR_DELIVERY','DELIVERED','CREATION_FAILED','DELIVERY_FAILED','RETURNED'))");

        // Every provider call, with NO customer data: only a digest of the payload.
        Schema::create('courier_requests', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('shipment_id')->nullable();
            $table->string('courier_code', 32);
            $table->string('operation', 16);
            $table->char('request_digest', 64);
            $table->integer('http_status')->nullable();
            $table->boolean('succeeded');
            $table->text('error_message')->nullable();
            $table->integer('duration_ms')->nullable();
            $table->dateTime('created_at', 6)->useCurrent();

            $table->foreign('shipment_id', 'courier_requests_shipment_fkey')
                ->references('id')->on('shipments')->nullOnDelete();
        });

        DB::statement('CREATE INDEX courier_requests_shipment_idx ON courier_requests (shipment_id, created_at DESC)');
        DB::statement("ALTER TABLE courier_requests
            ADD CONSTRAINT courier_requests_operation_check CHECK (operation COLLATE utf8mb4_bin IN ('CREATE','DETAILS','TRACK','CANCEL'))");

        // The registry rows must exist after `migrate` alone, as in the legacy migration.
        (new CourierSeeder)->run();
    }

    public function down(): void
    {
        Schema::dropIfExists('courier_requests');
        Schema::dropIfExists('shipments');
        Schema::dropIfExists('courier_location_mappings');
        Schema::dropIfExists('couriers');
    }
};
