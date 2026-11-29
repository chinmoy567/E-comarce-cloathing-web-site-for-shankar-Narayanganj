<?php

namespace App\Http\Controllers\Admin;

use App\Enums\ProductStatus;
use App\Exceptions\Conflict;
use App\Http\Requests\Admin\Catalogue\ProductListRequest;
use App\Http\Requests\Admin\Catalogue\StoreProductRequest;
use App\Http\Requests\Admin\Catalogue\UpdatePriceRequest;
use App\Http\Requests\Admin\Catalogue\UpdateProductRequest;
use App\Http\Requests\Admin\Catalogue\UpdateVisibilityRequest;
use App\Services\Catalogue\AttributeService;
use App\Services\Catalogue\CategoryService;
use App\Services\Catalogue\ProductImageService;
use App\Services\Catalogue\ProductService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * Product pages. Each route carries its own can:<permission> (list/show/edit product.update,
 * create product.create, delete product.delete, price product.price.manage, visibility
 * product.visibility.manage); the editor hides what the user cannot do, but the route is the control.
 */
final class ProductController extends CatalogueController
{
    public function __construct(
        private readonly ProductService $products,
        private readonly CategoryService $categories,
        private readonly AttributeService $attributes,
        private readonly ProductImageService $images,
    ) {}

    public function index(ProductListRequest $request): View
    {
        return view('admin.catalogue.products.index', [
            'products' => $this->products->paginate($request->filterValues(), $request->pageSize(), $request->page())->withQueryString(),
            'categories' => $this->categories->options(),
            'filters' => $request->filterValues(),
        ]);
    }

    public function create(): View
    {
        return view('admin.catalogue.products.create', [
            'categories' => $this->categories->options(),
            'attributeOptions' => $this->attributes->allWithValues(),
        ]);
    }

    public function store(StoreProductRequest $request): RedirectResponse
    {
        try {
            $product = $this->products->create($request->user('admin'), $request->validated());
        } catch (Conflict $e) { // duplicate SKU, or two variants with the same options
            return back()->withInput()->withErrors(['catalogue' => $e->getMessage()]);
        }

        return redirect()->route('admin.catalogue.products.show', $product->id)
            ->with('status', 'Product created. It is hidden until you make it Active.');
    }

    public function show(string $product): View
    {
        $model = $this->products->find($product);
        $images = $this->images->list($product)->map(fn ($i) => $this->images->present($i))->values()->all();

        return view('admin.catalogue.products.edit', [
            'product' => $model,
            'categories' => $this->categories->options(),
            'attributeOptions' => $this->attributes->allWithValues(),
            'images' => $images,
            'maxImages' => (int) config('frabrilike.storage.max_images_per_product'),
            'statuses' => ProductStatus::cases(),
        ]);
    }

    public function update(UpdateProductRequest $request, string $product): RedirectResponse
    {
        return $this->done(fn () => $this->products->update($request->user('admin'), $product, $request->changes()), 'Product saved.');
    }

    public function updatePrice(UpdatePriceRequest $request, string $product): RedirectResponse
    {
        return $this->done(fn () => $this->products->updatePrice($request->user('admin'), $product, $request->validated()), 'Price saved.');
    }

    public function updateVisibility(UpdateVisibilityRequest $request, string $product): RedirectResponse
    {
        return $this->done(fn () => $this->products->updateVisibility($request->user('admin'), $product, $request->status()), 'Visibility saved.');
    }

    public function destroy(Request $request, string $product): RedirectResponse
    {
        return $this->done(fn () => $this->products->delete($request->user('admin'), $product), 'Product deleted.', route('admin.catalogue.products.index'));
    }
}
