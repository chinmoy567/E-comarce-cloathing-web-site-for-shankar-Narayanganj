<?php

namespace App\Services\Catalogue;

use App\Enums\ProductStatus;
use App\Models\Category;
use App\Models\Product;
use App\Models\ProductAttributeValue;
use App\Models\ProductImage;
use App\Support\HtmlSanitizer;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * The customer-safe product projection (spec 07). Every public page and JSON route gets its data
 * from here, as plain arrays, so a view cannot print an internal column. Deliberately absent:
 * products.id / categories.id, stock_quantity, weight_grams, low_stock_threshold, created_by, and
 * any Inactive product or variant. Stock is published only as the derived isOutOfStock flag.
 * Variant ids are exposed on purpose (cart/order flows reference them; every order path revalidates).
 */
final class PublicProductService
{
    public const CACHE_TTL = 300;

    public const CACHE_KEYS = ['storefront.category-tree', 'storefront.facets', 'storefront.sitemap', 'storefront.homepage'];

    public function __construct(private readonly ProductImageService $images) {}

    public static function forgetCaches(): void
    {
        foreach (self::CACHE_KEYS as $key) {
            Cache::forget($key);
        }
    }

    // ---- listing ---------------------------------------------------------------------------

    /**
     * @param  array<string, mixed>  $filters  validated output of ProductListRequest::filterValues()
     * @return LengthAwarePaginator<int, array<string, mixed>>
     */
    public function paginate(array $filters, int $pageSize, int $page, ?string $search = null): LengthAwarePaginator
    {
        $query = $this->baseQuery();

        if (filled($filters['category'] ?? null)) {
            $ids = $this->categoryIdsIncludingChildren($filters['category']);
            $query->whereIn('products.category_id', $ids ?: ['-']);
        }

        // One variant must carry every chosen value: values of different attributes (size AND colour) all
        // have to match on the same variant, values of one attribute are alternatives.
        if (! empty($filters['attribute_value'])) {
            $groups = ProductAttributeValue::query()->whereIn('id', $filters['attribute_value'])->get()
                ->groupBy('attribute_id')->map(fn ($values) => $values->pluck('id')->all())->values()->all();
            if ($groups === []) {
                $query->whereRaw('1 = 0'); // unknown value ids match nothing
            } else {
                $query->whereExists(function ($q) use ($groups) {
                    $q->selectRaw('1')->from('product_variants as fv')
                        ->whereColumn('fv.product_id', 'products.id')->where('fv.is_active', true);
                    foreach ($groups as $ids) {
                        $q->whereExists(fn ($w) => $w->selectRaw('1')->from('product_variant_values as fvv')
                            ->whereColumn('fvv.variant_id', 'fv.id')->whereIn('fvv.attribute_value_id', $ids));
                    }
                });
            }
        }

        $minPrice = 'select min(coalesce(pv.price, products.base_price)) from product_variants pv where pv.product_id = products.id and pv.is_active = 1';
        if (filled($filters['min_price'] ?? null)) {
            $query->whereRaw("({$minPrice}) >= ?", [$filters['min_price']]);
        }
        if (filled($filters['max_price'] ?? null)) {
            $query->whereRaw("({$minPrice}) <= ?", [$filters['max_price']]);
        }
        if (! empty($filters['in_stock_only'])) {
            $query->whereExists(fn ($q) => $q->selectRaw('1')->from('product_variants as sv')
                ->whereColumn('sv.product_id', 'products.id')->where('sv.is_active', true)->where('sv.stock_quantity', '>', 0));
        }
        if (! empty($filters['featured'])) {
            $query->where('products.is_featured', true); // ACTIVE is already part of the visibility scope
        }

        if ($search !== null) {
            $escaped = addcslashes($search, '%_\\');
            $query->where(fn ($w) => $w->where('products.name', 'like', '%'.$escaped.'%')->orWhere('products.sku', 'like', '%'.$escaped.'%'))
                ->orderByRaw('(products.name like ?) desc', [$escaped.'%']);
        }

        match ($filters['sort'] ?? 'newest') {
            'price_asc' => $query->orderByRaw("({$minPrice}) asc"),
            'price_desc' => $query->orderByRaw("({$minPrice}) desc"),
            default => null,
        };
        $query->orderByDesc('products.created_at')->orderBy('products.id');

        $paginator = $query->paginate($pageSize, ['products.*'], 'page', $page);
        $paginator->setCollection($paginator->getCollection()->map(fn (Product $p) => $this->summary($p)));

        return $paginator;
    }

    /** @return Builder<Product> */
    private function baseQuery(): Builder
    {
        return Product::query()->visibleOnStorefront()->with([
            'category',
            'variants' => fn ($q) => $q->where('is_active', true),
            'images' => fn ($q) => $q->orderByDesc('is_primary')->orderBy('display_order'),
            'images.storageObject',
        ]);
    }

    /**
     * The one definition of "visible on the storefront" for other read models (the CMS homepage, spec 17).
     *
     * @return Builder<Product>
     */
    public function visibleQuery(): Builder
    {
        return $this->baseQuery();
    }

    /**
     * @param  iterable<Product>  $products
     * @return Collection<int, array<string, mixed>>
     */
    public function summaries(iterable $products): Collection
    {
        return collect($products)->map(fn (Product $p) => $this->summary($p))->values();
    }

    /** @return list<string> */
    private function categoryIdsIncludingChildren(string $slug): array
    {
        $category = Category::query()->where('slug', $slug)->where('status', ProductStatus::ACTIVE->value)->first();
        if ($category === null) {
            return [];
        }

        return array_merge([$category->id], Category::query()->where('parent_id', $category->id)->pluck('id')->all());
    }

    /** @return Collection<int, array<string, mixed>> */
    public function featured(int $limit = 8): Collection
    {
        return $this->baseQuery()->where('products.is_featured', true)->orderByDesc('products.created_at')->limit($limit)->get()
            ->map(fn (Product $p) => $this->summary($p));
    }

    /**
     * Customer-safe summaries of the visible products among $productIds, in the order given
     * (the wishlist). A hidden or deleted product is silently left out.
     *
     * @param  list<string>  $productIds
     * @return Collection<int, array<string, mixed>>
     */
    public function summariesFor(array $productIds): Collection
    {
        if ($productIds === []) {
            return collect();
        }

        $products = $this->baseQuery()->whereIn('products.id', $productIds)->get()->keyBy('id');

        return collect($productIds)->map(fn ($id) => $products->get($id))->filter()
            ->map(fn (Product $p) => $this->summary($p))->values();
    }

    /** Related products: newest visible products of the same category (spec 07 assumption 5). */
    public function related(Product $product, int $limit = 4): Collection
    {
        return $this->baseQuery()->where('products.category_id', $product->category_id)->where('products.id', '!=', $product->id)
            ->orderByDesc('products.created_at')->limit($limit)->get()->map(fn (Product $p) => $this->summary($p));
    }

    // ---- single product --------------------------------------------------------------------

    public function findVisibleBySlug(string $slug): ?Product
    {
        return $this->baseQuery()->where('products.slug', $slug)->first();
    }

    /** @return array<string, mixed> */
    public function summary(Product $product): array
    {
        $cheapest = $this->cheapestVariant($product);

        return [
            'slug' => $product->slug,
            'name' => $product->name,
            'categorySlug' => $product->category->slug,
            'price' => $cheapest['price'],
            'compareAtPrice' => $cheapest['compareAtPrice'],
            'discountPercent' => $cheapest['discountPercent'],
            'isFeatured' => (bool) $product->is_featured,
            'isOutOfStock' => $this->outOfStock($product),
            'primaryImage' => $this->primaryImage($product),
        ];
    }

    /** @return array<string, mixed> */
    public function detail(Product $product): array
    {
        $variants = $product->variants->where('is_active', true)->values();
        $valueRows = DB::table('product_variant_values as pvv')
            ->join('product_attribute_values as av', 'av.id', '=', 'pvv.attribute_value_id')
            ->join('product_attributes as a', 'a.id', '=', 'av.attribute_id')
            ->whereIn('pvv.variant_id', $variants->pluck('id'))
            ->orderBy('a.display_order')->orderBy('a.name')->orderBy('av.display_order')->orderBy('av.value')
            ->get(['pvv.variant_id', 'av.id as value_id', 'av.value', 'a.id as attribute_id', 'a.type', 'a.name as attribute_name']);

        $attributes = $valueRows->groupBy('attribute_id')->map(fn ($rows) => [
            'type' => $rows->first()->type,
            'name' => $rows->first()->attribute_name,
            'values' => $rows->unique('value_id')->map(fn ($r) => ['id' => $r->value_id, 'value' => $r->value])->values()->all(),
        ])->values()->all();

        $variantRows = $variants->map(function ($variant) use ($product, $valueRows) {
            [$price, $compare] = $this->variantPrice($product, $variant);

            return [
                'id' => $variant->id,
                'attributeValueIds' => $valueRows->where('variant_id', $variant->id)->pluck('value_id')->values()->all(),
                'price' => $price,
                'compareAtPrice' => $compare,
                'priceLabel' => format_bdt($price),
                'compareAtLabel' => $compare === null ? null : format_bdt($compare),
                'isOutOfStock' => (int) $variant->stock_quantity <= 0,
            ];
        })->values()->all();

        $category = $product->category;
        $crumbs = [];
        if ($category->parent_id !== null && ($parent = Category::query()->find($category->parent_id)) !== null) {
            $crumbs[] = ['name' => $parent->name, 'slug' => $parent->slug];
        }
        $crumbs[] = ['name' => $category->name, 'slug' => $category->slug];

        $detail = $this->summary($product) + [
            // Cleaned again on the way out: rows that bypassed the admin form (the legacy import) may hold unsanitized HTML.
            'description' => $product->description === null ? null : HtmlSanitizer::clean($product->description),
            'images' => $product->images->map(fn (ProductImage $i) => $this->image($i))->values()->all(),
            'attributes' => $attributes,
            'variants' => $variantRows,
            'breadcrumbs' => $crumbs,
        ];
        if (filled($product->sku)) {
            $detail['sku'] = $product->sku; // omitted entirely when null (§12.5)
        }

        return $detail;
    }

    // ---- navigation, facets, sitemap -------------------------------------------------------

    /** Active top-level categories with their active children.
     *
     * @return list<array{name: string, slug: string, children: list<array{name: string, slug: string}>}>
     */
    public function categoryTree(): array
    {
        return Cache::remember('storefront.category-tree', self::CACHE_TTL, function () {
            $active = Category::query()->where('status', ProductStatus::ACTIVE->value)->orderBy('display_order')->orderBy('name')->get();
            $children = $active->whereNotNull('parent_id')->groupBy('parent_id');

            return $active->whereNull('parent_id')->map(fn (Category $c) => [
                'name' => $c->name,
                'slug' => $c->slug,
                'children' => ($children[$c->id] ?? collect())->map(fn (Category $k) => ['name' => $k->name, 'slug' => $k->slug])->values()->all(),
            ])->values()->all();
        });
    }

    /** Filter options: attribute values used by an active variant of an active product. */
    public function facets(): array
    {
        return Cache::remember('storefront.facets', self::CACHE_TTL, function () {
            $rows = DB::table('product_attribute_values as av')
                ->join('product_attributes as a', 'a.id', '=', 'av.attribute_id')
                ->whereExists(fn ($q) => $q->selectRaw('1')->from('product_variant_values as pvv')
                    ->join('product_variants as v', 'v.id', '=', 'pvv.variant_id')
                    ->join('products as p', 'p.id', '=', 'v.product_id')
                    ->whereColumn('pvv.attribute_value_id', 'av.id')
                    ->where('v.is_active', true)->where('p.status', ProductStatus::ACTIVE->value))
                ->orderBy('a.display_order')->orderBy('a.name')->orderBy('av.display_order')->orderBy('av.value')
                ->get(['a.id as attribute_id', 'a.name', 'a.type', 'av.id', 'av.value']);

            return $rows->groupBy('attribute_id')->map(fn ($g) => [
                'name' => $g->first()->name,
                'type' => $g->first()->type,
                'values' => $g->map(fn ($r) => ['id' => $r->id, 'value' => $r->value])->values()->all(),
            ])->values()->all();
        });
    }

    /** @return array{products: Collection<int, Product>, categories: Collection<int, Category>} */
    public function sitemapEntries(): array
    {
        return [
            'products' => Product::query()->visibleOnStorefront()->orderBy('products.created_at')->get(['products.slug', 'products.updated_at']),
            'categories' => Category::query()->where('status', ProductStatus::ACTIVE->value)
                ->where(fn ($w) => $w->whereNull('parent_id')->orWhereExists(
                    fn ($p) => $p->selectRaw('1')->from('categories as pc')->whereColumn('pc.id', 'categories.parent_id')->where('pc.status', ProductStatus::ACTIVE->value)))
                ->orderBy('display_order')->get(['slug', 'updated_at']),
        ];
    }

    // ---- helpers ---------------------------------------------------------------------------

    private function outOfStock(Product $product): bool
    {
        return (int) $product->variants->where('is_active', true)->sum('stock_quantity') <= 0;
    }

    /** @return array{0: string, 1: ?string} effective price and compare-at of one variant */
    private function variantPrice(Product $product, $variant): array
    {
        $price = $variant->price ?? $product->base_price;
        $compare = $variant->price === null ? ($variant->compare_at_price ?? $product->compare_at_price) : $variant->compare_at_price;
        $compare = $compare !== null && (float) $compare > (float) $price ? $compare : null;

        return [(string) $price, $compare === null ? null : (string) $compare];
    }

    /** @return array{price: string, compareAtPrice: ?string, discountPercent: ?int} */
    private function cheapestVariant(Product $product): array
    {
        $best = null;
        foreach ($product->variants->where('is_active', true) as $variant) {
            [$price, $compare] = $this->variantPrice($product, $variant);
            if ($best === null || (float) $price < (float) $best[0]) {
                $best = [$price, $compare];
            }
        }
        [$price, $compare] = $best ?? [(string) $product->base_price, null];

        return [
            'price' => $price,
            'compareAtPrice' => $compare,
            'discountPercent' => $compare === null ? null : (int) round(((float) $compare - (float) $price) / (float) $compare * 100),
        ];
    }

    /** @return array{url: string, srcset: ?string, altText: ?string, width: ?int, height: ?int}|null */
    private function primaryImage(Product $product): ?array
    {
        $image = $product->images->first();

        return $image === null ? null : $this->image($image);
    }

    /** Only the display fields: no ids, no ordering flags. */
    private function image(ProductImage $image): array
    {
        $p = $this->images->present($image);

        return ['url' => $p['url'], 'srcset' => $p['srcset'], 'altText' => $p['altText'], 'width' => $p['width'], 'height' => $p['height']];
    }
}
