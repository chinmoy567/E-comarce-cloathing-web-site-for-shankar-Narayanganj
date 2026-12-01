<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Spec 15: courier status sync storage (legacy 0015). Every inbound courier
 * update (webhook or poll) is recorded with its outcome; webhook receipts keep
 * a digest only, never the body (it holds customer data).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('shipment_sync_events', function (Blueprint $table) {
            $table->uuid('id')->primary();
            // NULL when the update named a shipment we do not know (UNKNOWN_SHIPMENT).
            $table->uuid('shipment_id')->nullable();
            $table->string('courier_code', 32);
            $table->string('courier_order_id', 100)->nullable();
            $table->string('source', 16);
            $table->string('reported_status', 32)->nullable();
            $table->string('provider_event_id', 255)->nullable();
            $table->string('dedupe_key', 200);
            $table->dateTime('occurred_at', 6)->nullable();
            $table->boolean('applied');
            $table->string('skip_reason', 32)->nullable();
            $table->dateTime('created_at', 6)->useCurrent();
            // Duplicate backstop: one APPLIED event per (shipment, dedupe key); skipped
            // events do not compete, so an update skipped earlier can still apply later.
            // NULL shipment_id gives NULL, as in PostgreSQL. VIRTUAL: shipment_id has an
            // ON DELETE SET NULL FK, which MySQL refuses under a stored generated column.
            $table->string('applied_dedupe_key', 255)->nullable()
                ->virtualAs("IF(applied, CONCAT(TRIM(shipment_id), ':', dedupe_key), NULL)");

            $table->unique('applied_dedupe_key', 'shipment_sync_events_applied_uq');

            $table->foreign('shipment_id', 'shipment_sync_events_shipment_fkey')
                ->references('id')->on('shipments')->nullOnDelete();
        });

        DB::statement('CREATE INDEX shipment_sync_events_shipment_idx ON shipment_sync_events (shipment_id, created_at DESC)');
        // The legacy single skip_reason CHECK is split into a value set (mirrored by an
        // enum) and a shape rule; together they accept exactly the same rows.
        DB::statement("ALTER TABLE shipment_sync_events
            ADD CONSTRAINT shipment_sync_events_source_check CHECK (source COLLATE utf8mb4_bin IN ('WEBHOOK','POLL')),
            ADD CONSTRAINT shipment_sync_events_reported_status_check CHECK (reported_status COLLATE utf8mb4_bin IN ('NOT_CREATED','CREATING','CREATED','SHIPPED','IN_TRANSIT','OUT_FOR_DELIVERY','DELIVERED','CREATION_FAILED','DELIVERY_FAILED','RETURNED')),
            ADD CONSTRAINT shipment_sync_events_skip_reason_check CHECK (skip_reason COLLATE utf8mb4_bin IN ('DUPLICATE','STALE','INVALID_TRANSITION','UNKNOWN_SHIPMENT','UNRECOGNIZED_STATUS')),
            ADD CONSTRAINT shipment_sync_events_skip_reason_shape CHECK ((applied AND skip_reason IS NULL) OR (NOT applied AND skip_reason IS NOT NULL))");

        Schema::create('courier_webhook_deliveries', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('courier_code', 32);
            $table->boolean('signature_valid');
            $table->char('payload_digest', 64);
            $table->integer('http_status_returned');
            $table->dateTime('received_at', 6)->useCurrent();
        });

        DB::statement('CREATE INDEX courier_webhook_deliveries_received_idx ON courier_webhook_deliveries (courier_code, received_at DESC)');
    }

    public function down(): void
    {
        Schema::dropIfExists('courier_webhook_deliveries');
        Schema::dropIfExists('shipment_sync_events');
    }
};
