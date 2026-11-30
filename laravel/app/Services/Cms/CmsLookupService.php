<?php

namespace App\Services\Cms;

use App\Enums\ProductStatus;
use App\Models\Category;
use App\Models\Product;
use App\Services\Catalogue\ProductImageService;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;

/**
 * Minimal pickers for the CMS (spec 17 contract), so a Manager holding only cms.manage can choose products and
 * categories without product.update or category.manage. Only the fields a picker needs are returned.
 */
final class CmsLookupService
{
    public function __construct(private readonly ProductImageService $images) {}

    /** @return LengthAwarePaginator<int, array{id: string, name: string, slug: string, imageUrl: ?string, isActive: bool}> */
    public function products(?string $q, int $pageSize, int $page): LengthAwarePaginator
    {
        $paginator = Product::query()->with(['images' => fn ($i) => $i->orderByDesc('is_primary')->orderBy('display_order'), 'images.storageObject'])
            ->when($q, function ($query, $term) {
                $like = '%'.addcslashes($term, '\\%_').'%';
                $query->where(fn ($w) => $w->where('name', 'like', $like)->orWhere('sku', 'like', $like));
            })
            ->orderBy('name')->orderBy('id')->paginate($pageSize, ['products.*'], 'page', $page);

        $paginator->setCollection($paginator->getCollection()->map(fn (Product $p) => [
            'id' => $p->id,
            'name' => $p->name,
            'slug' => $p->slug,
            'imageUrl' => ($first = $p->images->first()) ? $this->images->present($first)['url'] : null,
            'isActive' => $p->status === ProductStatus::ACTIVE,
        ]));

        return $paginator;
    }

    /** @return LengthAwarePaginator<int, array{id: string, name: string, slug: string, parentId: ?string}> */
    public function categories(int $pageSize, int $page): LengthAwarePaginator
    {
        $paginator = Category::query()->orderBy('display_order')->orderBy('name')->orderBy('id')->paginate($pageSize, ['*'], 'page', $page);
        $paginator->setCollection($paginator->getCollection()->map(fn (Category $c) => [
            'id' => $c->id, 'name' => $c->name, 'slug' => $c->slug, 'parentId' => $c->parent_id,
        ]));

        return $paginator;
    }

    /**
     * The currently attached items in their saved order, in the lookup shape (so pickers prefill).
     *
     * @param  list<string>  $ids
     * @return list<array<string, mixed>>
     */
    public function productsById(array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $found = Product::query()->with(['images' => fn ($i) => $i->orderByDesc('is_primary')->orderBy('display_order'), 'images.storageObject'])
            ->whereIn('id', $ids)->get()->keyBy('id');

        return collect($ids)->map(fn ($id) => $found->get($id))->filter()->map(fn (Product $p) => [
            'id' => $p->id, 'name' => $p->name, 'slug' => $p->slug,
            'imageUrl' => ($first = $p->images->first()) ? $this->images->present($first)['url'] : null,
            'isActive' => $p->status === ProductStatus::ACTIVE,
        ])->values()->all();
    }

    /**
     * @param  list<string>  $ids
     * @return list<array<string, mixed>>
     */
    public function categoriesById(array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $found = Category::query()->whereIn('id', $ids)->get()->keyBy('id');

        return collect($ids)->map(fn ($id) => $found->get($id))->filter()->map(fn (Category $c) => [
            'id' => $c->id, 'name' => $c->name, 'slug' => $c->slug, 'parentId' => $c->parent_id,
        ])->values()->all();
    }
}
