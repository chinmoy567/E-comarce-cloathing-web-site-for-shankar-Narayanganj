<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\Cms\HomepageImageRequest;
use App\Http\Requests\Admin\Cms\LookupRequest;
use App\Services\Cms\CmsLookupService;
use App\Services\Cms\HomepageImageService;
use App\Services\Cms\HomepageService;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * The CMS helpers behind the Homepage Builder (spec 17): the image upload, the product/category pickers, and the
 * authenticated preview. All carry can:cms.manage. The preview is its own route, never a flag on the public page.
 */
final class HomepageSupportController extends Controller
{
    public function __construct(
        private readonly HomepageService $homepage,
        private readonly HomepageImageService $images,
        private readonly CmsLookupService $lookups,
    ) {}

    public function preview(Request $request): Response|JsonResponse
    {
        $data = $this->homepage->preview();

        if ($request->expectsJson()) {
            return ApiResponse::ok($data)->withHeaders(['Cache-Control' => 'no-store', 'X-Robots-Tag' => 'noindex']);
        }

        return response()->view('admin.content.homepage.preview', ['homepage' => $data])
            ->withHeaders(['Cache-Control' => 'no-store, private', 'X-Robots-Tag' => 'noindex, nofollow']);
    }

    public function image(HomepageImageRequest $request): JsonResponse
    {
        return ApiResponse::ok($this->images->upload($request->user('admin'), $request->uploadedFile(), $request->validated('kind')), 201);
    }

    public function productLookup(LookupRequest $request): JsonResponse
    {
        return ApiResponse::paginated($this->lookups->products($request->validated('q') ?: null, $request->pageSize(), $request->page()));
    }

    public function categoryLookup(LookupRequest $request): JsonResponse
    {
        return ApiResponse::paginated($this->lookups->categories($request->pageSize(), $request->page()));
    }
}
