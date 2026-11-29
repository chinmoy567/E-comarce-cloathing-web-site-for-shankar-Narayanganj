<?php

namespace App\Http\Controllers\Storefront;

use App\Http\Controllers\Controller;
use App\Services\Catalogue\PublicProductService;
use App\Support\SiteUrl;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;

/**
 * GET /sitemap.xml (spec 07). Built from the same visibility scope as the pages, cached an hour in the
 * database cache and cleared when the catalogue is edited. Out-of-stock products are listed; Inactive
 * ones are not. Every URL is on the canonical origin.
 */
class SitemapController extends Controller
{
    public function __invoke(PublicProductService $catalogue): Response
    {
        $xml = Cache::remember('storefront.sitemap', 3600, function () use ($catalogue) {
            $entries = $catalogue->sitemapEntries();
            $urls = [['loc' => SiteUrl::to(), 'lastmod' => null], ['loc' => SiteUrl::to('products'), 'lastmod' => null]];
            foreach ($entries['categories'] as $category) {
                $urls[] = ['loc' => SiteUrl::to('category/'.$category->slug), 'lastmod' => $category->updated_at];
            }
            foreach ($entries['products'] as $product) {
                $urls[] = ['loc' => SiteUrl::to('product/'.$product->slug), 'lastmod' => $product->updated_at];
            }

            return view('storefront.sitemap', ['urls' => $urls])->render();
        });

        return response($xml, 200, ['Content-Type' => 'application/xml; charset=UTF-8']);
    }
}
