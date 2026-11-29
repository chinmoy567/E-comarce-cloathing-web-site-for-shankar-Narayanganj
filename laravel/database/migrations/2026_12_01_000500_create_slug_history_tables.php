<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Spec 07: remembers a slug a product or category used to have, so an indexed URL
 * redirects (301) instead of becoming a 404 (seo skill §2).
 * UNIQUE(old_slug): an old slug can never repeat or clash with another history row;
 * the live-slug side of that rule is checked by SlugHistory::record().
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('product_slug_history', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('product_id');
            $table->string('old_slug', 255);
            $table->dateTime('created_at', 6)->useCurrent();

            $table->unique('old_slug', 'product_slug_history_old_slug_key');
            $table->index('product_id', 'product_slug_history_product_id_idx');
            $table->foreign('product_id', 'product_slug_history_product_id_fkey')
                ->references('id')->on('products')->cascadeOnDelete();
        });

        Schema::create('category_slug_history', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('category_id');
            $table->string('old_slug', 255);
            $table->dateTime('created_at', 6)->useCurrent();

            $table->unique('old_slug', 'category_slug_history_old_slug_key');
            $table->index('category_id', 'category_slug_history_category_id_idx');
            $table->foreign('category_id', 'category_slug_history_category_id_fkey')
                ->references('id')->on('categories')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('category_slug_history');
        Schema::dropIfExists('product_slug_history');
    }
};
