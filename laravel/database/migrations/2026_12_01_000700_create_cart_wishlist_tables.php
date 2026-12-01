<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Spec 09: server-side cart and wishlist (legacy 0020). cart_items has no price
 * column on purpose: prices are read from the catalogue on every request, so a
 * cart can never present a stale price as authoritative. No PII on these tables.
 *
 * The legacy carts_owner_check (customer_id IS NOT NULL OR token_hash IS NOT NULL)
 * is NOT created: MySQL rejects a CHECK on a column used by an FK with
 * ON DELETE CASCADE. CartService enforces it instead (spec 23 §4.3).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('carts', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('customer_id')->nullable();
            // SHA-256 of the cart_token cookie value.
            $table->char('token_hash', 64)->nullable();
            $table->string('status', 16)->default('ACTIVE');
            // Set when checkout turns the cart into an order (no FK, as in the legacy schema).
            $table->uuid('converted_order_id')->nullable();
            $table->dateTime('last_activity_at', 6)->useCurrent();
            $table->dateTime('created_at', 6)->useCurrent();
            $table->dateTime('updated_at', 6)->useCurrent()->useCurrentOnUpdate();
            // Exactly one ACTIVE cart per customer. VIRTUAL: customer_id has an
            // ON DELETE CASCADE FK, which MySQL refuses under a stored generated column.
            $table->uuid('active_customer_id')->nullable()->virtualAs("IF(status = 'ACTIVE', TRIM(customer_id), NULL)");

            $table->unique('token_hash', 'carts_token_hash_key');
            $table->unique('active_customer_id', 'carts_one_active_per_customer_key');
            $table->index(['status', 'last_activity_at'], 'carts_status_last_activity_idx');

            $table->foreign('customer_id', 'carts_customer_id_fkey')
                ->references('id')->on('customers')->cascadeOnDelete();
        });

        DB::statement("ALTER TABLE carts
            ADD CONSTRAINT carts_status_check CHECK (status COLLATE utf8mb4_bin IN ('ACTIVE','CONVERTED','ABANDONED'))");

        Schema::create('cart_items', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('cart_id');
            $table->uuid('product_variant_id');
            $table->integer('quantity');
            $table->dateTime('added_at', 6)->useCurrent();
            $table->dateTime('updated_at', 6)->useCurrent()->useCurrentOnUpdate();

            // One line per variant: adding it again increments the quantity.
            $table->unique(['cart_id', 'product_variant_id'], 'cart_items_cart_variant_key');

            $table->foreign('cart_id', 'cart_items_cart_id_fkey')
                ->references('id')->on('carts')->cascadeOnDelete();
            $table->foreign('product_variant_id', 'cart_items_variant_fkey')
                ->references('id')->on('product_variants')->restrictOnDelete();
        });

        DB::statement('ALTER TABLE cart_items
            ADD CONSTRAINT cart_items_quantity_check CHECK (quantity > 0 AND quantity <= 99)');

        // Products, not variants; registered customers only.
        Schema::create('wishlist_items', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('customer_id');
            $table->uuid('product_id');
            $table->dateTime('created_at', 6)->useCurrent();

            $table->unique(['customer_id', 'product_id'], 'wishlist_items_customer_product_key');

            $table->foreign('customer_id', 'wishlist_items_customer_fkey')
                ->references('id')->on('customers')->cascadeOnDelete();
            $table->foreign('product_id', 'wishlist_items_product_fkey')
                ->references('id')->on('products')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('wishlist_items');
        Schema::dropIfExists('cart_items');
        Schema::dropIfExists('carts');
    }
};
