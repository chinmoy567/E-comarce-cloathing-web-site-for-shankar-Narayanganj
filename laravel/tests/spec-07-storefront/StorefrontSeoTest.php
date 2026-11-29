<?php

use App\Models\Category;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\StorefrontHelpers;

/*
| Spec 07 SEO contract (tests 10-13, acceptance 8-12, 19): verified against rendered output, not against
| the presence of <x-seo> in a view (seo skill: "verify with real output").
*/

uses(RefreshDatabase::class, StorefrontHelpers::class);

beforeEach(fn () => $this->resetStorefrontState());

/** @return list<array> the decoded JSON-LD blocks of a page */
function jsonLdBlocks(string $html): array
{
    preg_match_all('#<script type="application/ld\+json"[^>]*>(.*?)</script>#s', $html, $m);

    return array_map(fn ($json) => json_decode($json, true, 512, JSON_THROW_ON_ERROR), $m[1]);
}

function metaContent(string $html, string $attr, string $name): ?string
{
    return preg_match('#<meta '.$attr.'="'.preg_quote($name, '#').'" content="([^"]*)"#', $html, $m) ? html_entity_decode($m[1]) : null;
}

describe('per-entity metadata (test 10)', function () {
    it('gives two products different titles, descriptions, OG images and JSON-LD', function () {
        $a = $this->makeProduct(['name' => 'Alpha Panjabi', 'description' => '<p>Alpha cotton</p>', 'base_price' => '1000.00']);
        $b = $this->makeProduct(['name' => 'Beta Saree', 'description' => '<p>Beta silk</p>', 'base_price' => '2000.00']);
        $this->withImage($a);
        $this->withImage($b);

        $pa = $this->get("/product/{$a->slug}")->getContent();
        $pb = $this->get("/product/{$b->slug}")->getContent();

        expect($pa)->toContain('<title>Alpha Panjabi | Frabrilike</title>')
            ->and($pb)->toContain('<title>Beta Saree | Frabrilike</title>')
            ->and(metaContent($pa, 'name', 'description'))->toContain('Alpha cotton')
            ->and(metaContent($pb, 'name', 'description'))->toContain('Beta silk')
            ->and(metaContent($pa, 'property', 'og:title'))->toBe('Alpha Panjabi | Frabrilike')
            ->and(metaContent($pa, 'property', 'og:image'))->not->toBe(metaContent($pb, 'property', 'og:image'))
            ->and(metaContent($pa, 'property', 'og:image'))->toStartWith('https://frabrilike.com/')
            ->and(metaContent($pa, 'property', 'og:type'))->toBe('product')
            ->and(metaContent($pa, 'name', 'twitter:card'))->toBe('summary_large_image')
            ->and(jsonLdBlocks($pa)[0]['name'])->toBe('Alpha Panjabi')
            ->and(jsonLdBlocks($pb)[0]['name'])->toBe('Beta Saree');
    });

    it('falls back to a store-level description, never an empty title', function () {
        $p = $this->makeProduct(['name' => 'Bare Tee', 'description' => null, 'base_price' => '500.00']);

        $html = $this->get("/product/{$p->slug}")->getContent();

        expect(metaContent($html, 'name', 'description'))->toContain('Bare Tee at Frabrilike')
            ->and($html)->not->toContain('undefined');
    });

    it('does not double-escape an apostrophe or ampersand in the title', function () {
        $p = $this->makeProduct(['name' => "Men's Panjabi & Cap"]);

        $this->get("/product/{$p->slug}")->assertSee("<title>Men&#039;s Panjabi &amp; Cap | Frabrilike</title>", false);
    });
});

describe('JSON-LD matches the visible page (test 11, acceptance 9)', function () {
    it('states the same price and availability the page shows', function () {
        $in = $this->makeProduct(['base_price' => '1250.00'], 4);
        $out = $this->makeProduct(['base_price' => '990.00'], 0);

        $htmlIn = $this->get("/product/{$in->slug}")->assertSee('৳ 1,250.00')->getContent();
        $htmlOut = $this->get("/product/{$out->slug}")->assertSee('Out of stock')->getContent();

        $offerIn = jsonLdBlocks($htmlIn)[0]['offers'];
        $offerOut = jsonLdBlocks($htmlOut)[0]['offers'];

        expect($offerIn)->toMatchArray(['priceCurrency' => 'BDT', 'price' => '1250.00', 'availability' => 'https://schema.org/InStock'])
            ->and($offerOut)->toMatchArray(['price' => '990.00', 'availability' => 'https://schema.org/OutOfStock']);
    });

    it('emits a BreadcrumbList matching the visible trail, and Organization + WebSite on the home page', function () {
        $parent = Category::factory()->create(['name' => 'Men']);
        $child = Category::factory()->create(['name' => 'Panjabi', 'parent_id' => $parent->id]);
        $p = $this->makeProduct(['name' => 'Crumb Tee'], 1, $child);

        $crumbs = jsonLdBlocks($this->get("/product/{$p->slug}")->getContent())[1];
        $names = array_column($crumbs['itemListElement'], 'name');
        $home = jsonLdBlocks($this->get('/')->getContent());

        expect($crumbs['@type'])->toBe('BreadcrumbList')->and($names)->toBe(['Home', 'Men', 'Panjabi', 'Crumb Tee'])
            ->and($home[0])->toMatchArray(['@type' => 'Organization', 'name' => 'Frabrilike', 'url' => 'https://frabrilike.com'])
            ->and($home[1]['@type'])->toBe('WebSite')->and($home[1]['potentialAction']['@type'])->toBe('SearchAction');
    });

    it('cannot be broken out of the script tag by a hostile product name', function () {
        $p = $this->makeProduct(['name' => 'Evil </script><script>alert(1)</script>']);

        $html = $this->get("/product/{$p->slug}")->getContent();

        expect($html)->not->toContain('</script><script>alert(1)')->and(jsonLdBlocks($html)[0]['name'])->toContain('Evil');
    });
});

describe('canonical URLs (test 12, acceptance 10)', function () {
    it('emits exactly one canonical on the configured domain, without tracking parameters', function () {
        $p = $this->makeProduct();

        foreach (["/product/{$p->slug}?utm_source=fb&fbclid=1", '/products', '/search?q=tee', '/'] as $url) {
            $html = $this->get($url)->getContent();
            expect(substr_count($html, 'rel="canonical"'))->toBe(1, $url)
                ->and($html)->not->toContain('utm_source');
        }
        $this->get("/product/{$p->slug}?utm_source=fb")->assertSee('<link rel="canonical" href="https://frabrilike.com/product/'.$p->slug.'">', false);
    });

    it('canonicalizes a product reached from a category to /product/{slug}', function () {
        $c = Category::factory()->create();
        $p = $this->makeProduct([], 1, $c);

        $this->get("/product/{$p->slug}?from=category/{$c->slug}")->assertSee('href="https://frabrilike.com/product/'.$p->slug.'"', false);
    });

    it('follows APP_URL so a staging copy canonicalizes to itself', function () {
        config(['site.url' => 'https://staging.frabrilike.com']);
        $p = $this->makeProduct();

        $this->get("/product/{$p->slug}")->assertSee('rel="canonical" href="https://staging.frabrilike.com/product/'.$p->slug.'"', false);
    });

    it('does not index filtered, re-sorted or searched views, and canonicalizes page 2 to itself', function () {
        $c = Category::factory()->create();
        $this->makeProduct([], 1, $c);

        expect($this->get('/products')->getContent())->not->toContain('noindex')
            ->and($this->get('/products?sort=price_asc')->getContent())->toContain('noindex, follow')
            ->and($this->get('/products?in_stock_only=1')->getContent())->toContain('noindex, follow')
            ->and($this->get('/search?q=tee')->getContent())->toContain('noindex, follow');
        $this->get('/products?page=2')->assertSee('rel="canonical" href="https://frabrilike.com/products?page=2"', false);
    });
});

describe('sitemap and robots (test 13, acceptance 11, 12)', function () {
    it('lists active products and categories on the canonical domain, with out-of-stock included and inactive excluded', function () {
        $c = Category::factory()->create();
        $hiddenCategory = Category::factory()->create(['status' => 'INACTIVE']);
        $live = $this->makeProduct([], 3, $c);
        $soldOut = $this->makeProduct([], 0);
        $hidden = $this->makeProduct($this->inactive());

        $response = $this->get('/sitemap.xml')->assertOk()->assertHeader('Content-Type', 'application/xml; charset=UTF-8');
        $xml = $response->getContent();

        expect($xml)->toStartWith('<?xml')->and(simplexml_load_string($xml))->not->toBeFalse()
            ->and($xml)->toContain("https://frabrilike.com/product/{$live->slug}")
            ->toContain("https://frabrilike.com/product/{$soldOut->slug}")
            ->toContain("https://frabrilike.com/category/{$c->slug}")
            ->not->toContain($hidden->slug)->not->toContain($hiddenCategory->slug)
            ->not->toContain('/admin')->not->toMatch('#<loc>http://#');
    });

    it('drops a product from the sitemap as soon as it is hidden (the cache is cleared on edit)', function () {
        $p = $this->makeProduct();
        $this->get('/sitemap.xml')->assertSee($p->slug);

        $p->update(['status' => 'INACTIVE']);

        $this->get('/sitemap.xml')->assertDontSee($p->slug);
    });

    it('disallows the private areas and names the canonical sitemap', function () {
        $body = $this->get('/robots.txt')->assertOk()->assertHeader('Content-Type', 'text/plain; charset=UTF-8')->getContent();

        expect($body)->toContain('Disallow: /admin')->toContain('Disallow: /api')->toContain('Disallow: /account')
            ->toContain('Disallow: /cart')->toContain('Disallow: /checkout')->toContain('Disallow: /preview')
            ->toContain('Sitemap: https://frabrilike.com/sitemap.xml');
        expect(file_exists(public_path('robots.txt')))->toBeFalse();
    });
});

describe('secrets and assets (acceptance 19)', function () {
    it('leaves no credential in the views or compiled assets', function () {
        $paths = array_merge(
            glob(resource_path('views/**/*.blade.php')) ?: [],
            glob(public_path('build/assets/*.js')) ?: [],
        );
        foreach ($paths as $path) {
            expect(file_get_contents($path))->not->toMatch('/DB_PASSWORD|APP_KEY|base64:[A-Za-z0-9+\/=]{40,}/');
        }
    });
});
