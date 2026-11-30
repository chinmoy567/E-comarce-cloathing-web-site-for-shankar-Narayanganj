<?php

use App\Enums\CmsStatus;
use App\Enums\CouponStatus;
use App\Enums\ProductEligibility;
use App\Enums\SectionType;
use App\Models\Category;
use App\Models\Coupon;
use App\Models\HomepageSection;
use App\Models\Product;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\Support\StorefrontHelpers;

/*
| Spec 17 tests required #7, #7a, #8 (13-homepage-cms §13.5, §13.6; the ON_SALE resolution): ports of the legacy
| productResolution.automaticRules, productResolution.onSale and productResolution.manualSelection tests, through the
| public homepage so the whole chain (visibility, projection, omission of empty lists) is exercised.
*/

uses(RefreshDatabase::class, StorefrontHelpers::class);

beforeEach(fn () => $this->resetStorefrontState());

/** A published carousel section; returns the product slugs the public homepage shows for it. */
function carouselSlugs(object $test, array $config, array $manualProducts = []): array
{
    Cache::flush();
    HomepageSection::query()->delete();
    $section = HomepageSection::factory()->create([
        'section_type' => SectionType::PRODUCT_CAROUSEL, 'status' => CmsStatus::ACTIVE, 'title' => 'List', 'content_config' => $config,
    ]);
    foreach (array_values($manualProducts) as $i => $product) {
        DB::table('homepage_section_products')->insert(['section_id' => $section->id, 'product_id' => $product->id, 'display_order' => $i]);
    }
    Cache::flush();

    $sections = $test->getJson('/api/homepage')->assertOk()->json('data.sections');

    return $sections === [] ? [] : array_column($sections[0]['products'], 'slug');
}

describe('automatic mode (§13.5)', function () {
    it('LATEST lists the newest active products first, up to the limit, and drops inactive and out-of-stock ones', function () {
        $old = $this->makeProduct(['created_at' => now()->subDays(3)]);
        $mid = $this->makeProduct(['created_at' => now()->subDays(2)]);
        $new = $this->makeProduct(['created_at' => now()->subDay()]);
        $this->makeProduct($this->inactive());
        $this->makeProduct([], stock: 0);

        expect(carouselSlugs($this, ['mode' => 'AUTOMATIC', 'rule' => 'LATEST', 'limit' => 8]))->toBe([$new->slug, $mid->slug, $old->slug]);
        expect(carouselSlugs($this, ['mode' => 'AUTOMATIC', 'rule' => 'LATEST', 'limit' => 2]))->toBe([$new->slug, $mid->slug]);
    });

    it('FEATURED lists only featured products and drops inactive and out-of-stock ones', function () {
        $featured = $this->makeProduct(['is_featured' => true]);
        $this->makeProduct(['is_featured' => false]);
        $this->makeProduct(['is_featured' => true] + $this->inactive());
        $this->makeProduct(['is_featured' => true], stock: 0);

        expect(carouselSlugs($this, ['mode' => 'AUTOMATIC', 'rule' => 'FEATURED', 'limit' => 8]))->toBe([$featured->slug]);
    });

    it('CATEGORY lists the category and its subcategories, and drops inactive and out-of-stock ones', function () {
        $parent = Category::factory()->create();
        $child = Category::factory()->create(['parent_id' => $parent->id]);
        $other = Category::factory()->create();
        $inParent = $this->makeProduct([], category: $parent);
        $inChild = $this->makeProduct([], category: $child);
        $this->makeProduct([], category: $other);
        $this->makeProduct($this->inactive(), category: $parent);
        $this->makeProduct([], stock: 0, category: $parent);

        expect(carouselSlugs($this, ['mode' => 'AUTOMATIC', 'rule' => 'CATEGORY', 'limit' => 8, 'categoryId' => $parent->id]))
            ->toEqualCanonicalizing([$inParent->slug, $inChild->slug]);
    });

    it('LATEST can be narrowed to one category', function () {
        $category = Category::factory()->create();
        $mine = $this->makeProduct([], category: $category);
        $this->makeProduct();

        expect(carouselSlugs($this, ['mode' => 'AUTOMATIC', 'rule' => 'LATEST', 'limit' => 8, 'categoryId' => $category->id]))->toBe([$mine->slug]);
    });
});

describe('ON_SALE (§13.5 and the spec 17 resolution)', function () {
    it('selects a product whose compare-at price is above its price, and not one with no compare-at price', function () {
        $sale = $this->makeProduct(['base_price' => '1000.00', 'compare_at_price' => '1500.00']);
        $this->makeProduct(['base_price' => '1000.00', 'compare_at_price' => null]);
        $this->makeProduct(['base_price' => '1000.00', 'compare_at_price' => '1000.00']);

        expect(carouselSlugs($this, ['mode' => 'AUTOMATIC', 'rule' => 'ON_SALE', 'limit' => 8]))->toBe([$sale->slug]);
    });

    it('is not empty under ordinary catalogue data, which is the defect this resolution prevents', function () {
        $this->makeProduct(['compare_at_price' => '2000.00']);

        expect(carouselSlugs($this, ['mode' => 'AUTOMATIC', 'rule' => 'ON_SALE', 'limit' => 8]))->not->toBeEmpty();
    });

    it('selects nothing for a storewide ALL_PRODUCTS coupon', function () {
        $this->makeProduct(['compare_at_price' => null]);
        Coupon::factory()->create(['status' => CouponStatus::ACTIVE, 'product_eligibility' => ProductEligibility::ALL_PRODUCTS]);

        expect(carouselSlugs($this, ['mode' => 'AUTOMATIC', 'rule' => 'ON_SALE', 'limit' => 8]))->toBe([]);
    });

    it('selects the products of an active product-restricted coupon, and of a category-restricted one', function () {
        $covered = $this->makeProduct();
        $category = Category::factory()->create();
        $inCategory = $this->makeProduct([], category: $category);
        $this->makeProduct();

        $byProduct = Coupon::factory()->create(['status' => CouponStatus::ACTIVE, 'product_eligibility' => ProductEligibility::SPECIFIC_PRODUCTS]);
        DB::table('coupon_products')->insert(['coupon_id' => $byProduct->id, 'product_id' => $covered->id]);
        $byCategory = Coupon::factory()->create(['status' => CouponStatus::ACTIVE, 'product_eligibility' => ProductEligibility::SPECIFIC_CATEGORIES]);
        DB::table('coupon_categories')->insert(['coupon_id' => $byCategory->id, 'category_id' => $category->id]);

        expect(carouselSlugs($this, ['mode' => 'AUTOMATIC', 'rule' => 'ON_SALE', 'limit' => 8]))->toEqualCanonicalizing([$covered->slug, $inCategory->slug]);
    });

    it('ignores an expired, draft or archived coupon', function () {
        $product = $this->makeProduct();
        foreach ([['expires_at' => now()->subDay(), 'starts_at' => now()->subMonth()], ['status' => CouponStatus::DRAFT], ['is_archived' => true]] as $state) {
            $coupon = Coupon::factory()->create($state + ['status' => CouponStatus::ACTIVE, 'product_eligibility' => ProductEligibility::SPECIFIC_PRODUCTS]);
            DB::table('coupon_products')->insert(['coupon_id' => $coupon->id, 'product_id' => $product->id]);
        }

        expect(carouselSlugs($this, ['mode' => 'AUTOMATIC', 'rule' => 'ON_SALE', 'limit' => 8]))->toBe([]);
    });

    it('lists a product that matches both sources exactly once, and still drops out-of-stock ones', function () {
        $both = $this->makeProduct(['compare_at_price' => '3000.00']);
        $coupon = Coupon::factory()->create(['status' => CouponStatus::ACTIVE, 'product_eligibility' => ProductEligibility::SPECIFIC_PRODUCTS]);
        DB::table('coupon_products')->insert(['coupon_id' => $coupon->id, 'product_id' => $both->id]);
        $this->makeProduct(['compare_at_price' => '3000.00'], stock: 0);

        expect(carouselSlugs($this, ['mode' => 'AUTOMATIC', 'rule' => 'ON_SALE', 'limit' => 8]))->toBe([$both->slug]);
    });
});

describe('manual mode (§13.6)', function () {
    it('keeps the order the admin chose, whatever the products featured flag', function () {
        $a = $this->makeProduct(['is_featured' => false]);
        $b = $this->makeProduct(['is_featured' => true]);
        $c = $this->makeProduct();

        expect(carouselSlugs($this, ['mode' => 'MANUAL', 'sort' => 'manually_selected'], [$c, $a, $b]))->toBe([$c->slug, $a->slug, $b->slug]);
    });

    it('hides an inactive product until it is active again, without the admin removing it', function () {
        $shown = $this->makeProduct();
        $hidden = $this->makeProduct();
        $hidden->update($this->inactive());

        expect(carouselSlugs($this, ['mode' => 'MANUAL', 'sort' => 'manually_selected'], [$hidden, $shown]))->toBe([$shown->slug]);

        $hidden->update(['status' => 'ACTIVE']);
        expect(carouselSlugs($this, ['mode' => 'MANUAL', 'sort' => 'manually_selected'], [$hidden, $shown]))->toBe([$hidden->slug, $shown->slug]);
    });

    it('keeps an out-of-stock product, which the card shows with its badge', function () {
        $soldOut = $this->makeProduct([], stock: 0);

        expect(carouselSlugs($this, ['mode' => 'MANUAL', 'sort' => 'manually_selected'], [$soldOut]))->toBe([$soldOut->slug]);

        $this->get('/')->assertSee('Out of stock');
    });

    it('drops the whole carousel when every chosen product is hidden', function () {
        $hidden = $this->makeProduct($this->inactive());

        expect(carouselSlugs($this, ['mode' => 'MANUAL', 'sort' => 'manually_selected'], [$hidden]))->toBe([]);
    });
});
