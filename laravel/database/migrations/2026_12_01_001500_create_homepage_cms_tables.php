<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Query\Expression;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Spec 17: CMS-driven homepage (legacy 0010). Campaigns, sections and four
 * ordered join tables that point at the catalogue by id only, so no product or
 * category data is duplicated.
 *
 * SCHEDULED / EXPIRED are computed labels, never stored. section_type is
 * immutable after creation: the legacy trigger is replaced by the
 * HomepageSection model's updating guard (spec 23 §4.4).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('campaigns', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('name', 150);
            $table->string('slug', 255);
            $table->text('description')->nullable();
            $table->dateTime('starts_at', 6)->nullable();
            $table->dateTime('ends_at', 6)->nullable();
            // ACTIVE is the stored default a campaign is created with (§13.7a).
            $table->string('status', 32)->default('ACTIVE');
            $table->json('hero_content')->nullable();
            $table->json('visual_theme')->nullable();
            $table->uuid('created_by')->nullable();
            $table->uuid('updated_by')->nullable();
            $table->dateTime('created_at', 6)->useCurrent();
            $table->dateTime('updated_at', 6)->useCurrent()->useCurrentOnUpdate();

            $table->unique('slug', 'campaigns_slug_key');
            $table->index('status', 'campaigns_status_idx');

            $table->foreign('created_by', 'campaigns_created_by_fkey')->references('id')->on('users');
            $table->foreign('updated_by', 'campaigns_updated_by_fkey')->references('id')->on('users');
        });

        DB::statement("ALTER TABLE campaigns
            ADD CONSTRAINT campaigns_status_check CHECK (status COLLATE utf8mb4_bin IN ('DRAFT','ACTIVE','DISABLED')),
            ADD CONSTRAINT campaigns_ends_after_starts_check CHECK (ends_at IS NULL OR starts_at IS NULL OR ends_at > starts_at)");

        Schema::create('homepage_sections', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('section_type', 32);
            $table->string('title', 255)->nullable();
            $table->string('subtitle', 255)->nullable();
            $table->integer('display_order');
            $table->string('status', 32)->default('DRAFT');
            $table->string('cta_label', 100)->nullable();
            $table->text('cta_url')->nullable();
            $table->string('secondary_cta_label', 100)->nullable();
            $table->text('secondary_cta_url')->nullable();
            $table->text('desktop_image_url')->nullable();
            $table->text('mobile_image_url')->nullable();
            $table->dateTime('starts_at', 6)->nullable();
            $table->dateTime('ends_at', 6)->nullable();
            $table->uuid('campaign_id')->nullable();
            $table->json('content_config')->default(new Expression('(JSON_OBJECT())'));
            $table->uuid('created_by')->nullable();
            $table->uuid('updated_by')->nullable();
            $table->dateTime('created_at', 6)->useCurrent();
            $table->dateTime('updated_at', 6)->useCurrent()->useCurrentOnUpdate();

            // §13.8 rendering order.
            $table->index(['status', 'display_order'], 'homepage_sections_status_display_order_idx');
            $table->index('campaign_id', 'homepage_sections_campaign_id_idx');

            // SET NULL, not CASCADE: deleting a campaign keeps the sections that used it.
            $table->foreign('campaign_id', 'homepage_sections_campaign_id_fkey')
                ->references('id')->on('campaigns')->nullOnDelete();
            $table->foreign('created_by', 'homepage_sections_created_by_fkey')->references('id')->on('users');
            $table->foreign('updated_by', 'homepage_sections_updated_by_fkey')->references('id')->on('users');
        });

        DB::statement("ALTER TABLE homepage_sections
            ADD CONSTRAINT homepage_sections_section_type_check CHECK (section_type COLLATE utf8mb4_bin IN ('HERO','CATEGORY_GRID','PRODUCT_CAROUSEL','CAMPAIGN_BANNER','PROMO_BANNER','CUSTOM_CONTENT')),
            ADD CONSTRAINT homepage_sections_status_check CHECK (status COLLATE utf8mb4_bin IN ('DRAFT','ACTIVE','DISABLED')),
            ADD CONSTRAINT homepage_sections_ends_after_starts_check CHECK (ends_at IS NULL OR starts_at IS NULL OR ends_at > starts_at),
            ADD CONSTRAINT homepage_sections_display_order_nonnegative_check CHECK (display_order >= 0)");

        // Four ordered join tables (§13.6, §13.6a). Each references the catalogue by id.
        $joins = [
            'homepage_section_products' => ['section_id', 'homepage_sections', 'product_id', 'products'],
            'homepage_section_categories' => ['section_id', 'homepage_sections', 'category_id', 'categories'],
            'campaign_products' => ['campaign_id', 'campaigns', 'product_id', 'products'],
            'campaign_categories' => ['campaign_id', 'campaigns', 'category_id', 'categories'],
        ];

        foreach ($joins as $name => [$ownerColumn, $ownerTable, $itemColumn, $itemTable]) {
            Schema::create($name, function (Blueprint $table) use ($name, $ownerColumn, $ownerTable, $itemColumn, $itemTable) {
                $table->uuid($ownerColumn);
                $table->uuid($itemColumn);
                $table->integer('display_order')->default(0);

                $table->primary([$ownerColumn, $itemColumn]);
                $table->index([$ownerColumn, 'display_order'], "{$name}_order_idx");

                $table->foreign($ownerColumn, "{$name}_{$ownerColumn}_fkey")
                    ->references('id')->on($ownerTable)->cascadeOnDelete();
                $table->foreign($itemColumn, "{$name}_{$itemColumn}_fkey")
                    ->references('id')->on($itemTable);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('campaign_categories');
        Schema::dropIfExists('campaign_products');
        Schema::dropIfExists('homepage_section_categories');
        Schema::dropIfExists('homepage_section_products');
        Schema::dropIfExists('homepage_sections');
        Schema::dropIfExists('campaigns');
    }
};
