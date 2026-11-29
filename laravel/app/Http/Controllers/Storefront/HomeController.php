<?php

namespace App\Http\Controllers\Storefront;

use App\Http\Controllers\Controller;
use App\Services\Catalogue\PublicProductService;
use Illuminate\View\View;

/** Interim landing page (spec 07 assumption 6): categories and featured products. Replaced by the CMS homepage in spec 17. */
class HomeController extends Controller
{
    public function __invoke(PublicProductService $catalogue): View
    {
        return view('storefront.home', [
            'categories' => $catalogue->categoryTree(),
            'featured' => $catalogue->featured(8),
        ]);
    }
}
