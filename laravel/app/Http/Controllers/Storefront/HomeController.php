<?php

namespace App\Http\Controllers\Storefront;

use App\Http\Controllers\Controller;
use App\Services\Catalogue\PublicProductService;
use App\Services\Cms\HomepageService;
use Illuminate\Support\Facades\Log;
use Illuminate\View\View;
use Throwable;

/**
 * The homepage (spec 17, 13-homepage-cms §13.8, §13.15), rendered entirely from CMS data in one pass. The
 * controller names no section: it hands over whatever is visible, in order. If the CMS data cannot be loaded, or
 * nothing is published yet, the page falls back to the latest products so the storefront is never blank; that
 * fallback is not CMS content and does not grow.
 */
class HomeController extends Controller
{
    public function __invoke(HomepageService $homepage, PublicProductService $catalogue): View
    {
        try {
            $data = $homepage->publicHomepage();
        } catch (Throwable $e) {
            Log::error('The homepage sections could not be loaded', ['exception' => $e::class, 'message' => $e->getMessage()]);
            $data = ['sections' => [], 'metadata' => null];
        }

        return view('storefront.home', [
            'sections' => $data['sections'],
            'metadata' => $data['metadata'],
            'fallback' => $data['sections'] === [] ? $this->fallback($catalogue) : collect(),
        ]);
    }

    private function fallback(PublicProductService $catalogue)
    {
        try {
            return $catalogue->paginate([], 8, 1)->getCollection();
        } catch (Throwable $e) {
            Log::error('The homepage fallback could not be loaded', ['exception' => $e::class]);

            return collect();
        }
    }
}
