<?php

namespace App\Http\Controllers\Storefront;

use App\Http\Controllers\Controller;
use App\Services\Catalogue\PublicProductService;
use App\Support\SiteUrl;
use App\Support\WhatsAppLink;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

/** GET /product/{slug} (spec 07). A hidden product is a plain 404, never a 403, so it cannot be probed. */
class ProductController extends Controller
{
    public function __construct(private readonly PublicProductService $catalogue) {}

    public function show(string $slug): View|RedirectResponse
    {
        $product = $this->catalogue->findVisibleBySlug($slug);

        if ($product === null) {
            // A renamed product keeps working: 301 to its current slug (seo skill §2).
            $current = DB::table('product_slug_history')
                ->join('products', 'products.id', '=', 'product_slug_history.product_id')
                ->where('product_slug_history.old_slug', $slug)->value('products.slug');
            abort_if($current === null || $this->catalogue->findVisibleBySlug($current) === null, 404);

            return redirect()->route('storefront.product', $current, 301);
        }

        $detail = $this->catalogue->detail($product);
        $canonical = SiteUrl::to('product/'.$detail['slug']);

        return view('storefront.product', [
            'product' => $detail,
            // spec 18: a variant id (already public on this page) for ViewContent (the summary shape stays customer-safe and unchanged).
            'metaContentId' => $detail['variants'][0]['id'] ?? null,
            'canonical' => $canonical,
            'related' => $this->catalogue->related($product),
            'whatsapp' => $this->whatsappLinks($detail, $canonical),
            'jsonLd' => $this->jsonLd($detail, $canonical),
        ]);
    }

    /**
     * One link per variant plus a default (no variant chosen), all built by the single helper.
     * The page's Alpine component only picks one; no wa.me URL is ever assembled in JavaScript.
     *
     * @return array{default: ?string, variants: array<string, ?string>}
     */
    private function whatsappLinks(array $detail, string $canonical): array
    {
        $values = [];
        foreach ($detail['attributes'] as $attribute) {
            foreach ($attribute['values'] as $value) {
                $values[$value['id']] = [$attribute['type'], $value['value']];
            }
        }

        $links = [];
        foreach ($detail['variants'] as $variant) {
            $size = $colour = null;
            foreach ($variant['attributeValueIds'] as $id) {
                [$type, $text] = $values[$id] ?? [null, null];
                $size = $type === 'SIZE' ? $text : $size;
                $colour = $type === 'COLOUR' ? $text : $colour;
            }
            $links[$variant['id']] = WhatsAppLink::build($detail['name'], $detail['sku'] ?? null, $size, $colour, $canonical);
        }

        return [
            'default' => WhatsAppLink::build($detail['name'], $detail['sku'] ?? null, null, null, $canonical),
            'variants' => $links,
        ];
    }

    /** Built from the same array the page renders, so structured data cannot disagree with the visible price/stock. */
    private function jsonLd(array $detail, string $canonical): array
    {
        $image = $detail['primaryImage']['url'] ?? null;
        $crumbs = [['name' => 'Home', 'url' => SiteUrl::to()]];
        foreach ($detail['breadcrumbs'] as $crumb) {
            $crumbs[] = ['name' => $crumb['name'], 'url' => SiteUrl::to('category/'.$crumb['slug'])];
        }
        $crumbs[] = ['name' => $detail['name'], 'url' => $canonical];

        $product = array_filter([
            '@context' => 'https://schema.org',
            '@type' => 'Product',
            'name' => $detail['name'],
            'image' => $image === null ? null : [SiteUrl::absolute($image)],
            'description' => filled($detail['description']) ? str($detail['description'])->stripTags()->squish()->limit(300)->toString() : null,
            'sku' => $detail['sku'] ?? null,
            'url' => $canonical,
            'offers' => [
                '@type' => 'Offer',
                'priceCurrency' => 'BDT',
                'price' => $detail['price'],
                'availability' => $detail['isOutOfStock'] ? 'https://schema.org/OutOfStock' : 'https://schema.org/InStock',
                'url' => $canonical,
            ],
        ], fn ($v) => $v !== null);

        return [$product, [
            '@context' => 'https://schema.org',
            '@type' => 'BreadcrumbList',
            'itemListElement' => array_map(fn ($c, $i) => ['@type' => 'ListItem', 'position' => $i + 1, 'name' => $c['name'], 'item' => $c['url']], $crumbs, array_keys($crumbs)),
        ]];
    }
}
