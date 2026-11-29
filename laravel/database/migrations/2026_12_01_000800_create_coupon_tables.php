<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Spec 10: coupons and their eligibility tables (legacy 0009). coupon_usages
 * needs orders, so it is created with the order tables.
 *
 * EXPIRED is not a stored status: it is computed (status = ACTIVE and now() >
 * expires_at), so it can never drift (§8.6). Code uniqueness is on the
 * normalized value, so SAVE20 and ' save20 ' collide in the database (§8.4a).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('coupons', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('code', 64);
            $table->string('code_normalized', 64)->storedAs('UPPER(TRIM(code))');
            $table->string('name', 150);
            $table->text('description')->nullable();
            $table->string('discount_type', 32);
            $table->decimal('discount_value', 12, 2);
            $table->decimal('minimum_order_amount', 12, 2)->nullable();
            $table->decimal('maximum_discount_amount', 12, 2)->nullable();
            $table->dateTime('starts_at', 6);
            $table->dateTime('expires_at', 6);
            $table->integer('usage_limit')->nullable();
            $table->unsignedInteger('usage_count')->default(0);
            $table->integer('per_customer_limit')->nullable();
            $table->string('customer_eligibility', 32)->default('ALL_CUSTOMERS');
            $table->uuid('eligible_customer_id')->nullable();
            $table->string('product_eligibility', 32)->default('ALL_PRODUCTS');
            $table->string('status', 32)->default('DRAFT');
            $table->boolean('is_archived')->default(false);
            $table->uuid('created_by')->nullable();
            $table->uuid('updated_by')->nullable();
            $table->dateTime('created_at', 6)->useCurrent();
            $table->dateTime('updated_at', 6)->useCurrent()->useCurrentOnUpdate();

            $table->unique('code_normalized', 'coupons_code_unique');
            $table->index(['status', 'is_archived', 'expires_at'], 'coupons_status_archived_expires_idx');

            $table->foreign('eligible_customer_id', 'coupons_eligible_customer_id_fkey')->references('id')->on('customers');
            $table->foreign('created_by', 'coupons_created_by_fkey')->references('id')->on('users');
            $table->foreign('updated_by', 'coupons_updated_by_fkey')->references('id')->on('users');
        });

        DB::statement("ALTER TABLE coupons
            ADD CONSTRAINT coupons_discount_type_check CHECK (discount_type COLLATE utf8mb4_bin IN ('PERCENTAGE','FIXED_AMOUNT')),
            ADD CONSTRAINT coupons_status_check CHECK (status COLLATE utf8mb4_bin IN ('DRAFT','ACTIVE','DISABLED')),
            ADD CONSTRAINT coupons_customer_eligibility_check CHECK (customer_eligibility COLLATE utf8mb4_bin IN ('ALL_CUSTOMERS','REGISTERED_CUSTOMERS_ONLY','SPECIFIC_CUSTOMER')),
            ADD CONSTRAINT coupons_product_eligibility_check CHECK (product_eligibility COLLATE utf8mb4_bin IN ('ALL_PRODUCTS','SPECIFIC_PRODUCTS','SPECIFIC_CATEGORIES')),
            ADD CONSTRAINT coupons_expires_after_starts_check CHECK (expires_at > starts_at),
            ADD CONSTRAINT coupons_discount_value_positive_check CHECK (discount_value > 0),
            ADD CONSTRAINT coupons_percentage_max_100_check CHECK (discount_type COLLATE utf8mb4_bin <> 'PERCENTAGE' OR discount_value <= 100),
            ADD CONSTRAINT coupons_max_discount_percentage_only_check CHECK (maximum_discount_amount IS NULL OR discount_type COLLATE utf8mb4_bin = 'PERCENTAGE'),
            ADD CONSTRAINT coupons_usage_limit_positive_check CHECK (usage_limit IS NULL OR usage_limit > 0),
            ADD CONSTRAINT coupons_per_customer_limit_positive_check CHECK (per_customer_limit IS NULL OR per_customer_limit > 0),
            ADD CONSTRAINT coupons_specific_customer_requires_id_check CHECK (customer_eligibility COLLATE utf8mb4_bin <> 'SPECIFIC_CUSTOMER' OR eligible_customer_id IS NOT NULL)");

        // §8.12: modelled now, unused in v1 (eligibility enforcement is deferred).
        Schema::create('coupon_products', function (Blueprint $table) {
            $table->uuid('coupon_id');
            $table->uuid('product_id');

            $table->primary(['coupon_id', 'product_id']);

            $table->foreign('coupon_id', 'coupon_products_coupon_id_fkey')
                ->references('id')->on('coupons')->cascadeOnDelete();
            $table->foreign('product_id', 'coupon_products_product_id_fkey')->references('id')->on('products');
        });

        Schema::create('coupon_categories', function (Blueprint $table) {
            $table->uuid('coupon_id');
            $table->uuid('category_id');

            $table->primary(['coupon_id', 'category_id']);

            $table->foreign('coupon_id', 'coupon_categories_coupon_id_fkey')
                ->references('id')->on('coupons')->cascadeOnDelete();
            $table->foreign('category_id', 'coupon_categories_category_id_fkey')->references('id')->on('categories');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('coupon_categories');
        Schema::dropIfExists('coupon_products');
        Schema::dropIfExists('coupons');
    }
};
