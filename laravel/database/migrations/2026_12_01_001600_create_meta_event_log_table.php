<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Spec 18: admin-managed Meta Pixel / Conversions API destinations and the log
 * of every server-side event (legacy 0007 + 0028).
 *
 * The access token is stored through Laravel's `encrypted` cast (APP_KEY), so
 * the legacy `LIKE 'v1:%'` ciphertext CHECK is dropped (spec 23 §4.3).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('meta_pixels', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('label', 80);
            $table->string('pixel_id', 20);
            $table->text('access_token_ciphertext');
            $table->string('test_event_code', 64)->nullable();
            $table->boolean('is_enabled')->default(true);
            $table->uuid('created_by')->nullable();
            $table->dateTime('created_at', 6)->useCurrent();
            $table->dateTime('updated_at', 6)->useCurrent()->useCurrentOnUpdate();

            $table->unique('pixel_id', 'meta_pixels_pixel_id_key');
            // The CAPI sender and the public pixel list read enabled rows only.
            $table->index(['is_enabled', 'created_at'], 'meta_pixels_enabled_idx');

            $table->foreign('created_by', 'meta_pixels_created_by_fkey')
                ->references('id')->on('users')->nullOnDelete();
        });

        DB::statement("ALTER TABLE meta_pixels
            ADD CONSTRAINT meta_pixels_label_len CHECK (CHAR_LENGTH(TRIM(label)) BETWEEN 1 AND 80),
            ADD CONSTRAINT meta_pixels_pixel_id_format CHECK (pixel_id REGEXP '^[0-9]{5,20}$'),
            ADD CONSTRAINT meta_pixels_test_code_format CHECK (test_event_code IS NULL OR test_event_code REGEXP '^[A-Za-z0-9_-]{1,64}$')");

        Schema::create('meta_event_log', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('event_id', 100);
            $table->string('event_name', 64);
            $table->uuid('order_id')->nullable();
            // The Meta pixel id the send went to. Plain text, not an FK, so the log
            // survives a pixel being deleted.
            $table->string('pixel_id', 20)->nullable();
            $table->string('channel', 32);
            $table->string('status', 16);
            $table->integer('http_status')->nullable();
            $table->text('error_message')->nullable();
            $table->decimal('value_amount', 12, 2)->nullable();
            $table->dateTime('sent_at', 6)->useCurrent();
            // Purchase fires exactly once per order AND destination (§6.3). A NULL
            // pixel_id folds into one '' slot, as COALESCE did in PostgreSQL. VIRTUAL:
            // order_id has an ON DELETE SET NULL FK, which MySQL refuses under a
            // stored generated column.
            $table->string('purchase_once_key', 120)->nullable()
                ->virtualAs("IF(event_name = 'Purchase' AND order_id IS NOT NULL, CONCAT(TRIM(order_id), ':', COALESCE(pixel_id, '')), NULL)");

            $table->unique('purchase_once_key', 'meta_event_log_purchase_once_per_pixel_key');
            $table->index('event_id', 'meta_event_log_event_id_idx');
            $table->index('order_id', 'meta_event_log_order_id_idx');
            $table->index('status', 'meta_event_log_status_idx');

            $table->foreign('order_id', 'meta_event_log_order_id_fkey')
                ->references('id')->on('orders')->nullOnDelete();
        });

        DB::statement('CREATE INDEX meta_event_log_sent_at_idx ON meta_event_log (sent_at DESC)');
        DB::statement('CREATE INDEX meta_event_log_pixel_sent_idx ON meta_event_log (pixel_id, sent_at DESC)');
        DB::statement("ALTER TABLE meta_event_log
            ADD CONSTRAINT meta_event_log_status_check CHECK (status COLLATE utf8mb4_bin IN ('SENT','FAILED','SKIPPED'))");
    }

    public function down(): void
    {
        Schema::dropIfExists('meta_event_log');
        Schema::dropIfExists('meta_pixels');
    }
};
