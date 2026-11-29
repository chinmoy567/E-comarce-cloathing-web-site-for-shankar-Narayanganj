<?php

namespace App\Http\Controllers\Storefront;

use App\Enums\ProductStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\Storefront\ProductListRequest;
use App\Http\Requests\Storefront\SearchRequest;
use App\Models\Category;
use App\Services\Catalogue\PublicProductService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

/** Public listing pages: /products, /category/{slug}, /search (spec 07). Read-only, no account needed. */
class CatalogueController extends Controller
{
    public function __construct(private readonly PublicProductService $catalogue) {}

    public function products(ProductListRequest $request): View
    {
        return view('storefront.catalogue.list', $this->listData(
            $request, $request->filterValues(), null, '/products', 'All products', 'Browse every product at '.config('site.name').'.',
        ));
    }

    public function category(ProductListRequest $request, string $slug): View|RedirectResponse
    {
        $category = Category::query()->where('slug', $slug)->first();

        if ($category === null) {
            // A renamed category keeps working: 301 to its current slug (seo skill §2).
            $current = DB::table('category_slug_history')
                ->join('categories', 'categories.id', '=', 'category_slug_history.category_id')
                ->where('category_slug_history.old_slug', $slug)->value('categories.slug');
            abort_if($current === null, 404);

            return redirect()->route('storefront.category', ['slug' => $current] + $request->query(), 301);
        }
        abort_unless($category->status === ProductStatus::ACTIVE && $this->parentIsActive($category), 404);

        $filters = $request->filterValues();
        $filters['category'] = $category->slug;

        $crumbs = [];
        if ($category->parent_id !== null) {
            $parent = Category::query()->find($category->parent_id);
            $crumbs[] = ['name' => $parent->name, 'url' => route('storefront.category', $parent->slug)];
        }
        $crumbs[] = ['name' => $category->name, 'url' => null];

        $description = filled($category->description)
            ? str($category->description)->stripTags()->squish()->limit(160)->toString()
            : 'Shop '.$category->name.' at '.config('site.name').'.';

        return view('storefront.catalogue.list', $this->listData(
            $request, $filters, $category, '/category/'.$category->slug, $category->name, $description,
        ) + ['breadcrumbs' => $crumbs]);
    }

    public function search(Request $request): View
    {
        $categories = $this->catalogue->categoryTree();
        if (! $request->query->has('q')) {
            return view('storefront.catalogue.search', ['term' => '', 'products' => null, 'categories' => $categories]);
        }

        $search = app(SearchRequest::class); // validates on resolve: 2-100 characters
        $products = $this->catalogue->paginate(['sort' => 'newest'], $search->pageSize(), $search->page(), $search->term())
            ->appends(['q' => $search->term()]);

        return view('storefront.catalogue.search', ['term' => $search->term(), 'products' => $products, 'categories' => $categories]);
    }

    /** @param array<string, mixed> $filters */
    private function listData(ProductListRequest $request, array $filters, ?Category $category, string $path, string $heading, string $description): array
    {
        return [
            'heading' => $heading,
            'description' => $description,
            'path' => $path,
            'category' => $category,
            'filters' => $filters,
            'activeFilters' => $this->activeFilterCount($filters, $category !== null),
            'sortChanged' => ($filters['sort'] ?? 'newest') !== 'newest',
            'products' => $this->catalogue->paginate($filters, $request->pageSize(), $request->page())->withQueryString(),
            'facets' => $this->catalogue->facets(),
            'categories' => $this->catalogue->categoryTree(),
            'breadcrumbs' => [],
        ];
    }

    private function parentIsActive(Category $category): bool
    {
        return $category->parent_id === null
            || Category::query()->whereKey($category->parent_id)->where('status', ProductStatus::ACTIVE->value)->exists();
    }

    /** @param array<string, mixed> $filters */
    private function activeFilterCount(array $filters, bool $insideCategory): int
    {
        return (! $insideCategory && filled($filters['category'] ?? null) ? 1 : 0)
            + count($filters['attribute_value'] ?? [])
            + (filled($filters['min_price'] ?? null) ? 1 : 0)
            + (filled($filters['max_price'] ?? null) ? 1 : 0)
            + (! empty($filters['in_stock_only']) ? 1 : 0)
            + (! empty($filters['featured']) ? 1 : 0);
    }
}
