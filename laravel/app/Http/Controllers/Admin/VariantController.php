<?php

namespace App\Http\Controllers\Admin;

use App\Http\Requests\Admin\Catalogue\StoreVariantRequest;
use App\Http\Requests\Admin\Catalogue\UpdateStockRequest;
use App\Http\Requests\Admin\Catalogue\UpdateVariantRequest;
use App\Services\Catalogue\ProductService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Variant and stock routes. Add/edit/delete carry can:product.variant.manage (a price field also
 * needs product.price.manage, checked by the Form Request); stock carries can:inventory.manage.
 */
final class VariantController extends CatalogueController
{
    public function __construct(private readonly ProductService $products) {}

    public function store(StoreVariantRequest $request, string $product): RedirectResponse
    {
        return $this->done(fn () => $this->products->createVariant($request->user('admin'), $product, $request->validated()), 'Variant added.');
    }

    public function update(UpdateVariantRequest $request, string $variant): RedirectResponse
    {
        return $this->done(fn () => $this->products->updateVariant($request->user('admin'), $variant, $request->changes()), 'Variant saved.');
    }

    public function destroy(Request $request, string $variant): RedirectResponse
    {
        return $this->done(fn () => $this->products->deleteVariant($request->user('admin'), $variant), 'Variant deleted.');
    }

    public function updateStock(UpdateStockRequest $request, string $variant): RedirectResponse
    {
        return $this->done(fn () => $this->products->adjustStock($request->user('admin'), $variant, (int) $request->validated('stock_quantity'), $request->validated('reason')), 'Stock saved.');
    }
}
