<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Storefront\ProductListRequest;
use App\Services\Catalogue\PublicProductService;
use Illuminate\Http\JsonResponse;

/** Public, read-only JSON for the navigation drawer and the "load more" button (spec 07). Customer-safe arrays only. */
class CatalogueController extends Controller
{
    public function __construct(private readonly PublicProductService $catalogue) {}

    public function categories(): JsonResponse
    {
        return response()->json(['data' => $this->catalogue->categoryTree()]);
    }

    public function products(ProductListRequest $request): JsonResponse
    {
        $page = $this->catalogue->paginate($request->filterValues(), $request->pageSize(), $request->page());

        return response()->json([
            'data' => $page->items(),
            'meta' => [
                'page' => $page->currentPage(),
                'pageSize' => $page->perPage(),
                'total' => $page->total(),
                'lastPage' => $page->lastPage(),
            ],
        ]);
    }
}
