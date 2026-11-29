<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\UploadImageRequest;
use App\Services\Catalogue\CategoryImageService;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/** A category's image (spec 06). Both routes carry can:category.manage. */
final class CategoryImageController extends Controller
{
    public function __construct(private readonly CategoryImageService $images) {}

    public function store(UploadImageRequest $request, string $category): JsonResponse|RedirectResponse
    {
        $updated = $this->images->upload($category, $request->uploadedFile(), $request->user('admin'));

        return $request->expectsJson()
            ? ApiResponse::ok(['imageUrl' => $updated->image_url], 201)
            : back()->with('status', 'Category image saved.');
    }

    public function destroy(Request $request, string $category): JsonResponse|RedirectResponse
    {
        $this->images->clear($category, $request->user('admin'));

        return $request->expectsJson()
            ? ApiResponse::ok(['imageUrl' => null])
            : back()->with('status', 'Category image removed.');
    }
}
