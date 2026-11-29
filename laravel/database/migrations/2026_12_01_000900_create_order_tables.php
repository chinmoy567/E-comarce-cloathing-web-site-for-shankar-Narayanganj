<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Specs 11 / 12 / 13: orders, order lines, coupon redemptions and the status
 * history. The final implemented legacy schema wins (spec 11 "Schema
 * precedence"): 0006 + 0009 FK + 0011 + 0012 + 0018 + 0021 + 0023, mapped per
 * spec 23 §4. The admin-panel indexes from legacy 0012 are created here too.
 *
 * Three independent status fields (§5.21.11). The shipment status lives on the
 * shipments row (courier tables). Status columns are written only by
 * OrderStateMachine (spec 12); the write guard comes in a later migration.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('orders', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('order_number', 100);
            $table->uuid('customer_id');
            $table->string('payment_method', 32);
            $table->string('order_status', 32);
            $table->string('payment_status', 32);
            $table->decimal('subtotal', 12, 2);
            $table->decimal('shipping_amount', 12, 2)->default(0);
            $table->string('shipping_zone_code', 64)->nullable();
            $table->uuid('coupon_id')->nullable();
            $table->decimal('discount_amount', 12, 2)->nullable();
            $table->decimal('total_amount', 12, 2);
            // Coupon snapshot (§8.23): a later coupon edit never changes a placed order.
            $table->string('coupon_code', 64)->nullable();
            $table->string('discount_type', 32)->nullable();
            $table->decimal('eligible_subtotal', 12, 2)->nullable();
            // Delivery address snapshot, same shape as customers (§2.9.2).
            $table->string('full_name', 255)->nullable();
            $table->string('phone_number', 20)->nullable();
            $table->string('division', 100)->nullable();
            $table->string('district', 100)->nullable();
            $table->string('area_unit_type', 32)->nullable();
            $table->string('area_unit_name', 150)->nullable();
            $table->string('ward_unit_type', 32)->nullable();
            $table->string('ward_unit_name', 150)->nullable();
            $table->text('detailed_address')->nullable();
            $table->string('postal_code', 20)->nullable();
            // A short note for the courier; length is bounded in the Form Request (250).
            $table->text('delivery_instructions')->nullable();
            // bKash (§3.1): unique across all orders; both nullable (COD has neither).
            $table->string('bkash_transaction_id', 64)->nullable();
            $table->string('idempotency_key', 100)->nullable();
            $table->uuid('payment_proof_object_id')->nullable();
            $table->dateTime('last_payment_rejected_at', 6)->nullable();
            // Operator-only note (§5.2).
            $table->text('internal_note')->nullable();
            $table->text('cancellation_reason')->nullable();
            $table->dateTime('cancelled_at', 6)->nullable();
            $table->uuid('cancelled_by')->nullable();
            $table->dateTime('created_at', 6)->useCurrent();
            $table->dateTime('updated_at', 6)->useCurrent()->useCurrentOnUpdate();

            $table->unique('order_number', 'orders_order_number_key');
            $table->unique('bkash_transaction_id', 'orders_bkash_transaction_id_key');
            $table->unique('idempotency_key', 'orders_idempotency_key_key');
            $table->index('customer_id', 'orders_customer_id_idx');
            $table->index('order_status', 'orders_order_status_idx');
            $table->index('payment_status', 'orders_payment_status_idx');
            $table->index(['payment_method', 'order_status'], 'orders_method_status_idx');

            $table->foreign('customer_id', 'orders_customer_id_fkey')->references('id')->on('customers');
            $table->foreign('cancelled_by', 'orders_cancelled_by_fkey')->references('id')->on('users');
            $table->foreign('coupon_id', 'orders_coupon_id_fkey')->references('id')->on('coupons');
            $table->foreign('payment_proof_object_id', 'orders_payment_proof_object_id_fkey')
                ->references('id')->on('storage_objects');
        });

        DB::statement('CREATE INDEX orders_created_at_idx ON orders (created_at DESC)');
        DB::statement('CREATE INDEX orders_status_payment_created_idx ON orders (order_status, payment_status, created_at DESC)');
        // orders_total_composition_check was NOT VALID in PostgreSQL (historical rows
        // may fail it). A fresh schema enforces it; legacy:import checks the exported
        // rows first and drops it only if some fail (spec 23 §4.3).
        DB::statement("ALTER TABLE orders
            ADD CONSTRAINT orders_payment_method_check CHECK (payment_method COLLATE utf8mb4_bin IN ('BKASH','COD')),
            ADD CONSTRAINT orders_order_status_check CHECK (order_status COLLATE utf8mb4_bin IN ('PENDING_CONFIRMATION','COD_VERIFICATION_PENDING','CONFIRMED','PROCESSING','DELIVERED','CANCELLED','RETURNED')),
            ADD CONSTRAINT orders_payment_status_check CHECK (payment_status COLLATE utf8mb4_bin IN ('PENDING_VERIFICATION','PAID_VERIFIED','REJECTED','PENDING_COLLECTION','PAID_COLLECTED')),
            ADD CONSTRAINT orders_discount_type_check CHECK (discount_type COLLATE utf8mb4_bin IN ('PERCENTAGE','FIXED_AMOUNT')),
            ADD CONSTRAINT orders_area_unit_type_check CHECK (area_unit_type COLLATE utf8mb4_bin IN ('UPAZILA','THANA')),
            ADD CONSTRAINT orders_ward_unit_type_check CHECK (ward_unit_type COLLATE utf8mb4_bin IN ('UNION','WARD')),
            ADD CONSTRAINT orders_subtotal_check CHECK (subtotal >= 0),
            ADD CONSTRAINT orders_shipping_amount_check CHECK (shipping_amount >= 0),
            ADD CONSTRAINT orders_total_amount_check CHECK (total_amount >= 0),
            ADD CONSTRAINT orders_total_composition_check CHECK (total_amount = subtotal - COALESCE(discount_amount, 0) + shipping_amount)");

        // Snapshots name / variant / price at order time, so the line keeps showing
        // what was charged after the catalogue changes.
        Schema::create('order_items', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('order_id');
            $table->uuid('product_id');
            $table->uuid('product_variant_id')->nullable();
            $table->string('product_name', 255);
            $table->string('variant_description', 255)->nullable();
            $table->decimal('unit_price', 12, 2);
            $table->integer('quantity');
            $table->decimal('line_total', 12, 2);
            $table->dateTime('created_at', 6)->useCurrent();

            $table->index('order_id', 'order_items_order_id_idx');
            $table->index('product_id', 'order_items_product_id_idx');

            $table->foreign('order_id', 'order_items_order_id_fkey')
                ->references('id')->on('orders')->cascadeOnDelete();
            $table->foreign('product_id', 'order_items_product_id_fkey')->references('id')->on('products');
            $table->foreign('product_variant_id', 'order_items_product_variant_id_fkey')
                ->references('id')->on('product_variants');
        });

        DB::statement('ALTER TABLE order_items
            ADD CONSTRAINT order_items_quantity_positive_check CHECK (quantity > 0),
            ADD CONSTRAINT order_items_unit_price_nonnegative_check CHECK (unit_price >= 0),
            ADD CONSTRAINT order_items_line_total_nonnegative_check CHECK (line_total >= 0)');

        // One row per redemption; per-customer limits count these rows (§8.24b).
        Schema::create('coupon_usages', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('coupon_id');
            $table->uuid('order_id');
            $table->uuid('customer_id');
            $table->decimal('discount_amount', 12, 2);
            $table->dateTime('used_at', 6)->useCurrent();

            // One coupon per order (§8.17); a retried order creation cannot record twice.
            $table->unique('order_id', 'coupon_usages_order_id_unique');
            $table->index(['coupon_id', 'customer_id'], 'coupon_usages_coupon_customer_idx');

            // RESTRICT: a coupon with any usage can never be hard-deleted (§8.9).
            $table->foreign('coupon_id', 'coupon_usages_coupon_id_fkey')
                ->references('id')->on('coupons')->restrictOnDelete();
            $table->foreign('order_id', 'coupon_usages_order_id_fkey')->references('id')->on('orders');
            $table->foreign('customer_id', 'coupon_usages_customer_id_fkey')->references('id')->on('customers');
        });

        // Append-only typed timeline of every status change (§5.21.11), written in the
        // same transaction as the audit row. Rows written in one transaction keep their
        // order through CURRENT_TIMESTAMP(6) plus ordered UUIDs.
        Schema::create('order_status_history', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('order_id');
            $table->string('status_field', 32);
            $table->string('previous_status', 32)->nullable();
            $table->string('new_status', 32);
            $table->text('reason')->nullable();
            $table->uuid('actor_user_id')->nullable();
            $table->string('actor_type', 16);
            $table->dateTime('created_at', 6)->useCurrent();

            $table->foreign('order_id', 'order_status_history_order_id_fkey')
                ->references('id')->on('orders')->cascadeOnDelete();
            $table->foreign('actor_user_id', 'order_status_history_actor_user_id_fkey')->references('id')->on('users');
        });

        DB::statement('CREATE INDEX order_status_history_order_id_idx ON order_status_history (order_id, created_at DESC)');
        DB::statement("ALTER TABLE order_status_history
            ADD CONSTRAINT order_status_history_status_field_check CHECK (status_field COLLATE utf8mb4_bin IN ('order_status','payment_status','shipment_status')),
            ADD CONSTRAINT order_status_history_actor_type_check CHECK (actor_type COLLATE utf8mb4_bin IN ('USER','SYSTEM'))");
    }

    public function down(): void
    {
        Schema::dropIfExists('order_status_history');
        Schema::dropIfExists('coupon_usages');
        Schema::dropIfExists('order_items');
        Schema::dropIfExists('orders');
    }
};
