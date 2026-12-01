<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Spec 05 catalogue: categories, products, attributes, variants and images.
 * Final legacy schema (backend/migrations/0005 + 0022), mapped per spec 23 §4.
 *
 * OUT_OF_STOCK is deliberately not a product status: it is derived from variant
 * stock at read time (05-admin-operations §5.1). Stock lives only on variants;
 * every product has at least one (a default variant with no attribute values).
 * The trigram search index has no MySQL equivalent: search uses LIKE on the
 * case-insensitive name column (spec 23 §4.1, open decision O-4).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('categories', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('parent_id')->nullable();
            $table->string('name', 255);
            $table->string('slug', 255);
            $table->text('description')->nullable();
            $table->integer('display_order')->default(0);
            $table->string('status', 32)->default('ACTIVE');
            $table->text('image_url')->nullable();
            $table->uuid('created_by')->nullable();
            $table->uuid('updated_by')->nullable();
            $table->dateTime('created_at', 6)->useCurrent();
            $table->dateTime('updated_at', 6)->useCurrent()->useCurrentOnUpdate();

            $table->unique('slug', 'categories_slug_key');
            $table->index(['parent_id', 'display_order'], 'categories_parent_display_order_idx');

            // RESTRICT: a category with children cannot be deleted.
            $table->foreign('parent_id', 'categories_parent_id_fkey')
                ->references('id')->on('categories')->restrictOnDelete();
            $table->foreign('created_by', 'categories_created_by_fkey')->references('id')->on('users');
            $table->foreign('updated_by', 'categories_updated_by_fkey')->references('id')->on('users');
        });

        DB::statement("ALTER TABLE categories
            ADD CONSTRAINT categories_status_check CHECK (status COLLATE utf8mb4_bin IN ('ACTIVE','INACTIVE')),
            ADD CONSTRAINT categories_parent_not_self CHECK (parent_id IS NULL OR parent_id <> id)");

        Schema::create('products', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('category_id');
            $table->string('name', 255);
            $table->string('slug', 255);
            $table->string('sku', 64)->nullable();
            $table->text('description')->nullable();
            $table->decimal('base_price', 12, 2);
            $table->decimal('compare_at_price', 12, 2)->nullable();
            $table->string('status', 32)->default('INACTIVE');
            $table->boolean('is_featured')->default(false);
            $table->integer('weight_grams')->nullable();
            $table->uuid('created_by')->nullable();
            $table->uuid('updated_by')->nullable();
            $table->dateTime('created_at', 6)->useCurrent();
            $table->dateTime('updated_at', 6)->useCurrent()->useCurrentOnUpdate();

            $table->unique('slug', 'products_slug_key');
            // sku is optional; MySQL allows many NULLs in a unique index.
            $table->unique('sku', 'products_sku_key');
            $table->index(['status', 'is_featured'], 'products_status_is_featured_idx');
            $table->index(['category_id', 'status'], 'products_category_id_status_idx');
            $table->index('name', 'products_name_idx');

            // RESTRICT: a category with products cannot be deleted.
            $table->foreign('category_id', 'products_category_id_fkey')
                ->references('id')->on('categories')->restrictOnDelete();
            $table->foreign('created_by', 'products_created_by_fkey')->references('id')->on('users');
            $table->foreign('updated_by', 'products_updated_by_fkey')->references('id')->on('users');
        });

        DB::statement('CREATE INDEX products_status_created_at_idx ON products (status, created_at DESC)');
        DB::statement("ALTER TABLE products
            ADD CONSTRAINT products_status_check CHECK (status COLLATE utf8mb4_bin IN ('ACTIVE','INACTIVE')),
            ADD CONSTRAINT products_base_price_check CHECK (base_price >= 0),
            ADD CONSTRAINT products_compare_at_price_check CHECK (compare_at_price IS NULL OR compare_at_price >= base_price)");

        Schema::create('product_attributes', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('type', 32);
            $table->string('name', 150);
            $table->integer('display_order')->default(0);
            $table->dateTime('created_at', 6)->useCurrent();
            $table->dateTime('updated_at', 6)->useCurrent()->useCurrentOnUpdate();
        });

        DB::statement("ALTER TABLE product_attributes
            ADD CONSTRAINT product_attributes_type_check CHECK (type COLLATE utf8mb4_bin IN ('SIZE','COLOUR','AGE_GROUP','OTHER'))");

        Schema::create('product_attribute_values', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('attribute_id');
            $table->string('value', 150);
            $table->integer('display_order')->default(0);
            $table->dateTime('created_at', 6)->useCurrent();

            $table->unique(['attribute_id', 'value'], 'product_attribute_values_attribute_id_value_key');
            $table->index('attribute_id', 'product_attribute_values_attribute_id_idx');

            $table->foreign('attribute_id', 'product_attribute_values_attribute_id_fkey')
                ->references('id')->on('product_attributes')->restrictOnDelete();
        });

        Schema::create('product_variants', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('product_id');
            $table->string('sku', 64)->nullable();
            $table->decimal('price', 12, 2)->nullable();
            $table->decimal('compare_at_price', 12, 2)->nullable();
            $table->integer('stock_quantity')->default(0);
            $table->integer('low_stock_threshold')->default(5);
            $table->boolean('is_active')->default(true);
            $table->dateTime('created_at', 6)->useCurrent();
            $table->dateTime('updated_at', 6)->useCurrent()->useCurrentOnUpdate();

            $table->unique('sku', 'product_variants_sku_key');
            $table->index('product_id', 'product_variants_product_id_idx');

            $table->foreign('product_id', 'product_variants_product_id_fkey')
                ->references('id')->on('products')->cascadeOnDelete();
        });

        // The structural backstop behind the oversell rule (§5.1).
        DB::statement('ALTER TABLE product_variants
            ADD CONSTRAINT product_variants_stock_quantity_check CHECK (stock_quantity >= 0)');

        Schema::create('product_variant_values', function (Blueprint $table) {
            $table->uuid('variant_id');
            $table->uuid('attribute_value_id');

            $table->primary(['variant_id', 'attribute_value_id']);
            $table->index('attribute_value_id', 'product_variant_values_attribute_value_id_idx');

            $table->foreign('variant_id', 'product_variant_values_variant_id_fkey')
                ->references('id')->on('product_variants')->cascadeOnDelete();
            // RESTRICT: an attribute value in use by a variant cannot be deleted.
            $table->foreign('attribute_value_id', 'product_variant_values_attribute_value_id_fkey')
                ->references('id')->on('product_attribute_values')->restrictOnDelete();
        });

        // storage_path holds the public URL; storage_object_id (FK added with
        // storage_objects) links the stored file so a delete can remove it too.
        Schema::create('product_images', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('product_id');
            $table->text('storage_path');
            $table->string('alt_text', 255)->nullable();
            $table->integer('display_order')->default(0);
            $table->boolean('is_primary')->default(false);
            $table->uuid('storage_object_id')->nullable();
            // At most one primary image per product (replaces UNIQUE (product_id) WHERE
            // is_primary). VIRTUAL, not STORED: MySQL refuses a stored generated column
            // whose base column has an ON DELETE CASCADE foreign key.
            $table->uuid('primary_product_id')->nullable()->virtualAs('IF(is_primary, TRIM(product_id), NULL)');
            $table->dateTime('created_at', 6)->useCurrent();

            $table->index('product_id', 'product_images_product_id_idx');
            $table->unique('primary_product_id', 'product_images_one_primary_per_product_key');

            $table->foreign('product_id', 'product_images_product_id_fkey')
                ->references('id')->on('products')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('product_images');
        Schema::dropIfExists('product_variant_values');
        Schema::dropIfExists('product_variants');
        Schema::dropIfExists('product_attribute_values');
        Schema::dropIfExists('product_attributes');
        Schema::dropIfExists('products');
        Schema::dropIfExists('categories');
    }
};
