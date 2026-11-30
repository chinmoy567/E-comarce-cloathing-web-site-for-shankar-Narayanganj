<?php

namespace App\Services\Cms;

use App\Enums\ProductStatus;
use App\Models\Category;
use App\Services\Catalogue\PublicProductService;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Resolves a PRODUCT_CAROUSEL's products (13-homepage-cms §13.5, §13.6). Everything goes through
 * PublicProductService::visibleQuery(), so "visible on the storefront" has one definition and the result is
 * the customer-safe summary shape (no internal field can leak through a CMS surface).
 *
 * Automatic lists also drop out-of-stock products (§13.5); a manual list keeps them, with the badge (§13.6).
 */
final class ProductResolver
{
    public function __construct(private readonly PublicProductService $catalogue) {}

    /**
     * @param  array<string, mixed>  $config  a PRODUCT_CAROUSEL content_config
     * @param  list<string>  $manualIds  the section's ordered manual product ids
     * @return Collection<int, array<string, mixed>>
     */
    public function resolve(array $config, array $manualIds, CarbonImmutable $now): Collection
    {
        return ($config['mode'] ?? 'MANUAL') === 'AUTOMATIC'
            ? $this->automatic($config, $now)
            : $this->manual($manualIds);
    }

    /** @param list<string> $ids */
    public function manual(array $ids): Collection
    {
        return $this->catalogue->summariesFor($ids);
    }

    /** @param array<string, mixed> $config */
    public function automatic(array $config, CarbonImmutable $now): Collection
    {
        $limit = max(1, min(24, (int) ($config['limit'] ?? 8)));
        $rule = (string) ($config['rule'] ?? 'LATEST');

        $query = $this->catalogue->visibleQuery()
            // §13.5: a promotional list must not advertise what cannot be bought.
            ->whereExists(fn ($q) => $q->selectRaw('1')->from('product_variants as sv')
                ->whereColumn('sv.product_id', 'products.id')->where('sv.is_active', true)->where('sv.stock_quantity', '>', 0));

        $categoryId = $config['categoryId'] ?? null;
        if ($rule === 'CATEGORY' || ($categoryId !== null && in_array($rule, ['LATEST', 'FEATURED'], true))) {
            $query->whereIn('products.category_id', $this->categoryIdsWithChildren((string) $categoryId) ?: ['-']);
        }

        match ($rule) {
            'FEATURED' => $query->where('products.is_featured', true),
            'ON_SALE' => $this->onSale($query, $now),
            default => null,
        };

        return $this->catalogue->summaries($query->orderByDesc('products.created_at')->orderBy('products.id')->limit($limit)->get());
    }

    /**
     * §13.5 / spec 17 "ON_SALE resolution": the union, deduplicated, of
     *  A) a visible price reduction already in the catalogue (compare_at_price above the price), and
     *  B) products covered by an ACTIVE, in-schedule, product- or category-restricted coupon.
     * A storewide (ALL_PRODUCTS) coupon is deliberately not counted. This only selects what to display; it
     * never feeds a total.
     *
     * @param  Builder<\App\Models\Product>  $query
     */
    private function onSale(Builder $query, CarbonImmutable $now): void
    {
        $query->where(function (Builder $w) use ($now) {
            $w->where(fn ($a) => $a->whereNotNull('products.compare_at_price')->whereColumn('products.compare_at_price', '>', 'products.base_price'))
                ->orWhereExists(fn ($q) => $q->selectRaw('1')->from('product_variants as dv')
                    ->whereColumn('dv.product_id', 'products.id')->where('dv.is_active', true)->whereNotNull('dv.compare_at_price')
                    ->whereRaw('dv.compare_at_price > coalesce(dv.price, products.base_price)'))
                ->orWhereIn('products.id', $this->couponProductIds($now))
                ->orWhereIn('products.category_id', $this->couponCategoryIds($now));
        });
    }

    /** @return \Illuminate\Database\Query\Builder */
    private function liveCoupons(string $eligibility, CarbonImmutable $now)
    {
        return DB::table('coupons')->where('status', 'ACTIVE')->where('is_archived', false)
            ->where('product_eligibility', $eligibility)->where('starts_at', '<=', $now)->where('expires_at', '>=', $now);
    }

    private function couponProductIds(CarbonImmutable $now)
    {
        return DB::table('coupon_products')->select('product_id')
            ->whereIn('coupon_id', $this->liveCoupons('SPECIFIC_PRODUCTS', $now)->select('id'));
    }

    private function couponCategoryIds(CarbonImmutable $now)
    {
        return DB::table('coupon_categories')->select('category_id')
            ->whereIn('coupon_id', $this->liveCoupons('SPECIFIC_CATEGORIES', $now)->select('id'));
    }

    /** @return list<string> the category and its direct subcategories (the tree is two levels deep) */
    private function categoryIdsWithChildren(string $id): array
    {
        $category = Category::query()->whereKey($id)->where('status', ProductStatus::ACTIVE->value)->first();
        if ($category === null) {
            return [];
        }

        return array_merge([$category->id], Category::query()->where('parent_id', $category->id)->pluck('id')->all());
    }
}
