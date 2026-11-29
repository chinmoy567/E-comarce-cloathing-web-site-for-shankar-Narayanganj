<?php

namespace App\Http\Controllers\Admin;

use App\Exceptions\NotFound;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\ReorderImagesRequest;
use App\Http\Requests\Admin\UpdateImageRequest;
use App\Http\Requests\Admin\UploadImageRequest;
use App\Models\Product;
use App\Models\ProductImage;
use App\Services\Catalogue\ProductImageService;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * Product image routes (spec 06). Each route carries can:product.image.manage (list: product.update);
 * the service repeats nothing about permissions but locks and audits every change.
 * Answers JSON to a caller that asks for it (the upload widget), otherwise redirects back to the page.
 */
final class ProductImageController extends Controller
{
    public function __construct(private readonly ProductImageService $images) {}

    public function index(Request $request, string $product): View|JsonResponse
    {
        $items = $this->images->list($product)->map(fn (ProductImage $i) => $this->images->present($i))->values()->all();

        if ($request->expectsJson()) {
            return ApiResponse::ok($items);
        }

        return view('admin.catalogue.product-images', [
            'product' => Product::query()->find($product) ?? throw new NotFound('Product not found.'),
            'images' => $items,
            'maxImages' => (int) config('frabrilike.storage.max_images_per_product'),
        ]);
    }

    public function store(UploadImageRequest $request, string $product): JsonResponse|RedirectResponse
    {
        $image = $this->images->upload($product, $request->uploadedFile(), $request->validated('alt_text'), $request->user('admin'));

        return $request->expectsJson()
            ? ApiResponse::ok($this->images->present($image), 201)
            : $this->back($product, 'Image uploaded.');
    }

    public function reorder(ReorderImagesRequest $request, string $product): JsonResponse|RedirectResponse
    {
        $items = $this->images->reorder($product, $request->imageIds(), $request->user('admin'));

        return $request->expectsJson()
            ? ApiResponse::ok($items->map(fn (ProductImage $i) => $this->images->present($i))->values()->all())
            : $this->back($product, 'Image order saved.');
    }

    public function update(UpdateImageRequest $request, string $image): JsonResponse|RedirectResponse
    {
        $updated = $this->images->updateAltText($image, $request->validated('alt_text'), $request->user('admin'));

        return $request->expectsJson()
            ? ApiResponse::ok($this->images->present($updated))
            : $this->back($updated->product_id, 'Description saved.');
    }

    public function primary(Request $request, string $image): JsonResponse|RedirectResponse
    {
        $updated = $this->images->setPrimary($image, $request->user('admin'));

        return $request->expectsJson()
            ? ApiResponse::ok($this->images->present($updated))
            : $this->back($updated->product_id, 'Main image changed.');
    }

    public function destroy(Request $request, string $image): JsonResponse|RedirectResponse
    {
        $productId = ProductImage::query()->whereKey($image)->value('product_id') ?? throw new NotFound('Image not found.');
        $this->images->delete($image, $request->user('admin'));

        return $request->expectsJson()
            ? ApiResponse::ok(['deleted' => true])
            : $this->back($productId, 'Image deleted.');
    }

    private function back(string $productId, string $message): RedirectResponse
    {
        return redirect()->route('admin.catalogue.products.images.manage', $productId)->with('status', $message);
    }
}
