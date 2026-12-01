<?php

use App\Enums\ProductStatus;
use App\Models\Category;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Services\Catalogue\PublicProductService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Tests\Support\StorefrontHelpers;

/*
| Spec 07 (storefront browsing, search, product detail) - tests required 1-9, 15 and acceptance 1-7, 14-17, 20.
| The project's tests/spec-07-order-state-machine folder is the legacy spec-12 name; this folder is the
| implementation-spec-07 storefront.
*/

uses(RefreshDatabase::class, StorefrontHelpers::class);

beforeEach(fn () => $this->resetStorefrontState());

function slugsOnList($response): array
{
    return collect($response->json('data'))->pluck('slug')->all();
}

describe('visibility scope (test 1, 2, 4)', function () {
    it('keeps an Inactive product out of the list, search, JSON, sitemap and detail page', function () {
        $hidden = $this->makeProduct(['name' => 'Hidden Panjabi', 'status' => ProductStatus::INACTIVE]);
        $shown = $this->makeProduct(['name' => 'Shown Panjabi']);

        $this->get('/products')->assertOk()->assertSee('Shown Panjabi')->assertDontSee('Hidden Panjabi');
        $this->get('/search?q=Panjabi')->assertOk()->assertSee('Shown Panjabi')->assertDontSee('Hidden Panjabi');
        expect(slugsOnList($this->getJson('/api/catalogue/products')))->toBe([$shown->slug]);
        $this->get('/sitemap.xml')->assertSee("/product/{$shown->slug}", false)->assertDontSee($hidden->slug);
        $this->get("/product/{$hidden->slug}")->assertNotFound();
    });

    it('keeps a product in an Inactive category out of every surface', function () {
        $category = Category::factory()->create(['status' => ProductStatus::INACTIVE]);
        $p = $this->makeProduct(['name' => 'Orphan Tee'], 5, $category);

        $this->get('/products')->assertDontSee('Orphan Tee');
        $this->get('/search?q=Orphan')->assertDontSee('Orphan Tee');
        $this->get('/sitemap.xml')->assertDontSee($p->slug);
        $this->get("/product/{$p->slug}")->assertNotFound();
        $this->get("/category/{$category->slug}")->assertNotFound();
    });

    it('keeps a product in a category whose parent is Inactive out of every surface', function () {
        $parent = Category::factory()->create(['status' => ProductStatus::INACTIVE]);
        $child = Category::factory()->create(['parent_id' => $parent->id]);
        $p = $this->makeProduct(['name' => 'Nested Tee'], 5, $child);

        $this->get('/products')->assertDontSee('Nested Tee');
        $this->get("/product/{$p->slug}")->assertNotFound();
        $this->get("/category/{$child->slug}")->assertNotFound();
        $this->get('/sitemap.xml')->assertDontSee($child->slug);
    });

    it('keeps a product whose every variant is inactive out of every surface', function () {
        $p = $this->makeProduct(['name' => 'Dormant Tee'], 5, null, ['is_active' => false]);

        $this->get('/products')->assertDontSee('Dormant Tee');
        $this->get('/search?q=Dormant')->assertDontSee('Dormant Tee');
        $this->get('/sitemap.xml')->assertDontSee($p->slug);
        $this->get("/product/{$p->slug}")->assertNotFound();
    });

    it('answers a hidden product exactly like a missing one: 404, never 403 (test 2)', function () {
        $hidden = $this->makeProduct($this->inactive());

        $a = $this->get("/product/{$hidden->slug}");
        $b = $this->get('/product/no-such-product-at-all');

        expect($a->status())->toBe(404)->and($b->status())->toBe(404)
            ->and(preg_replace('/nonce="[^"]+"/', '', $a->getContent()))->toBe(preg_replace('/nonce="[^"]+"/', '', $b->getContent()));
    });

    it('never surfaces an Inactive product in a featured query (test 4)', function () {
        $this->makeProduct(['name' => 'Hidden Star', 'status' => ProductStatus::INACTIVE, 'is_featured' => true]);
        $star = $this->makeProduct(['name' => 'Visible Star', 'is_featured' => true]);
        $this->makeProduct(['name' => 'Plain One']);

        expect(slugsOnList($this->getJson('/api/catalogue/products?featured=1')))->toBe([$star->slug]);
        $this->get('/')->assertSee('Visible Star')->assertDontSee('Hidden Star');
    });

    it('ignores inactive variants when pricing a product', function () {
        $p = $this->makeProduct(['base_price' => '900.00'], 3, null, ['price' => '700.00']);
        ProductVariant::factory()->create(['product_id' => $p->id, 'price' => '100.00', 'is_active' => false]);

        expect($this->getJson('/api/catalogue/products')->json('data.0.price'))->toBe('700.00');
    });
});

describe('derived stock (test 3)', function () {
    it('lists and serves a fully out-of-stock product, and flips back with no status write', function () {
        $p = $this->makeProduct(['name' => 'Sold Out Tee'], 0);

        $this->get('/products')->assertSee('Sold Out Tee')->assertSee('Out of stock');
        $this->get("/product/{$p->slug}")->assertOk()->assertSee('Out of stock');
        expect($this->getJson('/api/catalogue/products')->json('data.0.isOutOfStock'))->toBeTrue();

        ProductVariant::query()->where('product_id', $p->id)->update(['stock_quantity' => 4]);
        expect($this->getJson('/api/catalogue/products')->json('data.0.isOutOfStock'))->toBeFalse()
            ->and(Product::find($p->id)->status)->toBe(ProductStatus::ACTIVE);
    });

    it('hides out-of-stock products only when the customer asks (in_stock_only)', function () {
        $this->makeProduct(['name' => 'Gone Tee'], 0);
        $have = $this->makeProduct(['name' => 'Have Tee'], 2);

        expect(slugsOnList($this->getJson('/api/catalogue/products?in_stock_only=1')))->toBe([$have->slug]);
    });
});

describe('filters, sort and pagination (test 9, acceptance 1, 16)', function () {
    it('filters by category including its subcategories', function () {
        $parent = Category::factory()->create();
        $child = Category::factory()->create(['parent_id' => $parent->id]);
        $inParent = $this->makeProduct([], 1, $parent);
        $inChild = $this->makeProduct([], 1, $child);
        $this->makeProduct([], 1);

        $slugs = slugsOnList($this->getJson('/api/catalogue/products?category='.$parent->slug));

        expect($slugs)->toHaveCount(2)->toContain($inParent->slug, $inChild->slug);
    });

    it('filters by price range and sorts by price', function () {
        $cheap = $this->makeProduct(['base_price' => '500.00']);
        $mid = $this->makeProduct(['base_price' => '1500.00']);
        $dear = $this->makeProduct(['base_price' => '3000.00']);

        expect(slugsOnList($this->getJson('/api/catalogue/products?sort=price_asc')))->toBe([$cheap->slug, $mid->slug, $dear->slug])
            ->and(slugsOnList($this->getJson('/api/catalogue/products?sort=price_desc')))->toBe([$dear->slug, $mid->slug, $cheap->slug])
            ->and(slugsOnList($this->getJson('/api/catalogue/products?min_price=1000&max_price=2000')))->toBe([$mid->slug]);
    });

    it('filters by attribute value and needs every chosen attribute to match', function () {
        $p = $this->makeVariantProduct([], [['M', 'Navy', 3], ['L', 'Red', 3]]);
        $other = $this->makeVariantProduct([], [['S', 'Navy', 3]]);
        $idOf = fn (App\Models\Product $product, string $value) => DB::table('product_attribute_values as av')
            ->join('product_variant_values as pvv', 'pvv.attribute_value_id', '=', 'av.id')
            ->join('product_variants as v', 'v.id', '=', 'pvv.variant_id')
            ->where('v.product_id', $product->id)->where('av.value', $value)->value('av.id');
        $q = fn (string ...$vals) => '/api/catalogue/products?'.implode('&', array_map(fn ($v) => 'attribute_value[]='.$v, $vals));

        expect(slugsOnList($this->getJson($q($idOf($p, 'M')))))->toBe([$p->slug])
            ->and(slugsOnList($this->getJson($q($idOf($p, 'M'), $idOf($p, 'Navy')))))->toBe([$p->slug])
            // L and Navy both exist on the product but never on one variant: no match.
            ->and(slugsOnList($this->getJson($q($idOf($p, 'L'), $idOf($p, 'Navy')))))->toBe([])
            ->and(slugsOnList($this->getJson($q($idOf($other, 'S')))))->toBe([$other->slug]);
        $this->getJson($q('00000000-0000-0000-0000-000000000000'))->assertOk()->assertJsonCount(0, 'data');
    });

    it('offers New, Price low to high and high to low, and no Rating sort', function () {
        $this->makeProduct();

        $this->get('/products')->assertSee('New')->assertSee('Price (Low to High)')->assertSee('Price (High to Low)')->assertDontSee('Rating');
        $this->getJson('/api/catalogue/products?sort=rating')->assertStatus(400);
    });

    it('paginates and refuses a page size over 48; applies the default when omitted', function () {
        Product::factory()->count(30)->create(['category_id' => ($c = Category::factory()->create())->id])
            ->each(fn ($p) => ProductVariant::factory()->create(['product_id' => $p->id]));

        $json = $this->getJson('/api/catalogue/products');
        expect($json->json('data'))->toHaveCount(24)->and($json->json('meta.total'))->toBe(30)->and($json->json('meta.pageSize'))->toBe(24);
        $this->getJson('/api/catalogue/products?page_size=48')->assertOk();
        $this->getJson('/api/catalogue/products?page_size=1000')->assertStatus(400)->assertJsonPath('error.code', 'VALIDATION_ERROR');
        $this->getJson('/api/catalogue/products?page=2')->assertOk()->assertJsonCount(6, 'data');
        $this->get('/products?page=2')->assertOk()->assertSee('Page 2 of 2');
    });

    it('shows the empty state with a clear-filters action', function () {
        $this->makeProduct(['base_price' => '500.00']);

        $this->get('/products?min_price=9000')->assertOk()->assertSee('No products found')->assertSee('Clear filters');
    });

    it('tolerates tracking parameters on a listing URL', function () {
        $this->makeProduct();

        $this->get('/products?utm_source=fb&fbclid=abc')->assertOk();
    });
});

describe('search (tests 7, 8, acceptance 6, 7)', function () {
    it('finds products by name and by SKU', function () {
        $this->makeProduct(['name' => 'Cotton Panjabi', 'sku' => 'PJ-001']);
        $this->makeProduct(['name' => 'Silk Saree']);

        $this->get('/search?q=panjabi')->assertOk()->assertSee('Cotton Panjabi')->assertDontSee('Silk Saree');
        $this->get('/search?q=PJ-001')->assertSee('Cotton Panjabi');
    });

    it('ranks names that start with the term first', function () {
        $contains = $this->makeProduct(['name' => 'Red Panjabi']);
        $starts = $this->makeProduct(['name' => 'Panjabi Classic']);

        $html = $this->get('/search?q=Panjabi')->getContent();

        expect(strpos($html, 'Panjabi Classic'))->toBeLessThan(strpos($html, 'Red Panjabi'));
        expect([$contains->id, $starts->id])->toHaveCount(2);
    });

    it('rejects a one-character and a 200-character term', function () {
        $this->get('/search?q=a')->assertRedirect('/search')->assertSessionHasErrors('q', null, 'catalogue');
        $this->get('/search?q='.str_repeat('x', 200))->assertRedirect('/search')->assertSessionHasErrors('q', null, 'catalogue');
        $this->followingRedirects()->get('/search?q=a')->assertSee('between 2 and 100 characters');
    });

    it('treats quotes, %, _, backslash and SQL comments as plain text', function () {
        $this->makeProduct(['name' => '100% Cotton Tee']);
        $this->makeProduct(['name' => 'Plain Tee']);

        foreach (["'; DROP TABLE products; --", '"', '%%', '__', '\\', '\\\\%', "a' OR '1'='1"] as $term) {
            $this->get('/search?q='.urlencode($term.'x'))->assertOk();
        }
        // "%" is escaped, so it matches the literal percent sign and not "everything".
        $this->get('/search?q='.urlencode('100%'))->assertSee('100% Cotton Tee')->assertDontSee('Plain Tee');
        $this->get('/search?q=%25%25')->assertDontSee('Plain Tee');
        expect(DB::table('products')->count())->toBe(2);
    });

    it('echoes the term as text, never as markup', function () {
        $response = $this->get('/search?q='.urlencode('<img src=x onerror=alert(1)>'));

        $response->assertOk()->assertDontSee('<img src=x onerror=alert(1)>', false)
            ->assertSee('&lt;img src=x onerror=alert(1)&gt;', false);
    });

    it('tells the customer where to go when nothing matches', function () {
        Category::factory()->create(['name' => 'Panjabi Range']);

        $this->get('/search?q=zzzz')->assertOk()->assertSee('No products found')->assertSee('Panjabi Range');
    });
});

describe('customer-safe projection (test 5, acceptance 4)', function () {
    it('publishes exactly the documented key sets', function () {
        $p = $this->makeVariantProduct(['sku' => 'TS-1', 'description' => '<p>Soft</p>'], [['M', 'Navy', 3]]);
        $this->withImage($p);
        $service = app(PublicProductService::class);
        $model = $service->findVisibleBySlug($p->slug);

        $summary = array_keys($service->summary($model));
        $detail = array_keys($service->detail($model));
        sort($summary);
        sort($detail);

        expect($summary)->toBe(['categorySlug', 'compareAtPrice', 'discountPercent', 'isFeatured', 'isOutOfStock', 'name', 'price', 'primaryImage', 'slug'])
            ->and($detail)->toBe(['attributes', 'breadcrumbs', 'categorySlug', 'compareAtPrice', 'description', 'discountPercent', 'images', 'isFeatured', 'isOutOfStock', 'name', 'price', 'primaryImage', 'sku', 'slug', 'variants'])
            ->and(array_keys($service->detail($model)['variants'][0]))->toBe(['id', 'attributeValueIds', 'price', 'compareAtPrice', 'priceLabel', 'compareAtLabel', 'isOutOfStock']);
    });

    it('omits sku entirely when the product has none', function () {
        $p = $this->makeProduct(['sku' => null]);

        expect(array_key_exists('sku', app(PublicProductService::class)->detail(app(PublicProductService::class)->findVisibleBySlug($p->slug))))->toBeFalse();
    });

    it('leaks no internal id, stock count, weight or creator into pages or JSON', function () {
        $creator = App\Models\User::factory()->admin()->create();
        $category = Category::factory()->create();
        $p = $this->makeProduct(['weight_grams' => 987654, 'created_by' => $creator->id], 31337, $category, ['low_stock_threshold' => 7777]);
        $this->withImage($p);

        $pages = [
            $this->get('/')->getContent(),
            $this->get('/products')->getContent(),
            $this->get("/category/{$category->slug}")->getContent(),
            $this->get('/search?q='.urlencode($p->name))->getContent(),
            $this->get("/product/{$p->slug}")->getContent(),
            $this->getJson('/api/catalogue/products')->getContent(),
            $this->getJson('/api/catalogue/categories')->getContent(),
        ];
        foreach ($pages as $body) {
            foreach ([$p->id, $category->id, $creator->id, '31337', '987654', '7777', 'stock_quantity', 'weight_grams', 'created_by'] as $secret) {
                expect($body)->not->toContain((string) $secret);
            }
        }
    });
});

describe('slug redirects (test 6, acceptance 5)', function () {
    it('301s an old product slug to the current one and lands on a 200', function () {
        $p = $this->makeProduct(['slug' => 'new-slug']);
        DB::table('product_slug_history')->insert(['id' => (string) Str::uuid(), 'product_id' => $p->id, 'old_slug' => 'old-slug']);

        $this->get('/product/old-slug')->assertStatus(301)->assertRedirect('/product/new-slug');
        $this->followingRedirects()->get('/product/old-slug')->assertOk()->assertSee($p->name);
        $this->get('/product/never-existed')->assertNotFound();
    });

    it('does not redirect from the history of a hidden product', function () {
        $p = $this->makeProduct(['slug' => 'gone-now', 'status' => ProductStatus::INACTIVE]);
        DB::table('product_slug_history')->insert(['id' => (string) Str::uuid(), 'product_id' => $p->id, 'old_slug' => 'gone-before']);

        $this->get('/product/gone-before')->assertNotFound();
    });

    it('301s an old category slug and keeps the query string', function () {
        $c = Category::factory()->create(['slug' => 'fresh-name']);
        DB::table('category_slug_history')->insert(['id' => (string) Str::uuid(), 'category_id' => $c->id, 'old_slug' => 'stale-name']);

        $this->get('/category/stale-name?sort=price_asc')->assertStatus(301)->assertRedirect('/category/fresh-name?sort=price_asc');
    });

    it('refuses the same old slug twice (unique across history)', function () {
        $p = $this->makeProduct();
        DB::table('product_slug_history')->insert(['id' => (string) Str::uuid(), 'product_id' => $p->id, 'old_slug' => 'dup']);

        expect(fn () => DB::table('product_slug_history')->insert(['id' => (string) Str::uuid(), 'product_id' => $p->id, 'old_slug' => 'dup']))
            ->toThrow(Illuminate\Database\UniqueConstraintViolationException::class);
    });
});

describe('product detail page (acceptance 3, 13-15)', function () {
    it('renders name, description, price and image in the HTML, with no JavaScript needed', function () {
        $p = $this->makeProduct(['name' => 'Eid Panjabi', 'description' => '<p>Soft cotton</p>', 'base_price' => '2500.00']);
        $this->withImage($p, 'Front view');

        $this->get("/product/{$p->slug}")->assertOk()->assertSee('Eid Panjabi')->assertSee('Soft cotton', false)
            ->assertSee('৳ 2,500.00')->assertSee('alt="Front view"', false);
    });

    it('shows Buy Now when in stock and Add to Wishlist (no Buy Now) when out of stock (§12.3)', function () {
        $in = $this->makeProduct([], 3);
        $out = $this->makeProduct([], 0);

        $this->get("/product/{$in->slug}")->assertSee('Buy Now')->assertDontSee('Add to Wishlist');
        $this->get("/product/{$out->slug}")->assertSee('Add to Wishlist')->assertDontSee('Buy Now');
    });

    it('shows a struck-through compare-at price and the discount', function () {
        $p = $this->makeProduct(['base_price' => '800.00', 'compare_at_price' => '1000.00']);

        $this->get("/product/{$p->slug}")->assertSee('৳ 800.00')->assertSee('৳ 1,000.00')->assertSee('-20%');
    });

    it('lists related products from the same category with the shared card', function () {
        $category = Category::factory()->create();
        $main = $this->makeProduct(['name' => 'Main Tee'], 2, $category);
        $this->makeProduct(['name' => 'Sibling Tee'], 2, $category);
        $this->makeProduct(['name' => 'Stranger Tee'], 2);

        $this->get("/product/{$main->slug}")->assertSee('You may also like')->assertSee('Sibling Tee')->assertDontSee('Stranger Tee');
    });

    it('renders the option buttons and sends the variant list for the selector', function () {
        $p = $this->makeVariantProduct([], [['M', 'Navy', 3], ['L', 'Red', 0]]);

        $html = $this->get("/product/{$p->slug}")->assertOk()->getContent();

        expect(substr_count($html, 'data-option'))->toBe(4)
            ->and($html)->toContain('data-variants=')->and($html)->toContain('x-data="variantSelector"');
    });
});

describe('shared product card (test 15) and navigation (acceptance 20)', function () {
    it('renders the same card markup on the category page, search page and related section', function () {
        $category = Category::factory()->create(['name' => 'Shirts']);
        $a = $this->makeProduct(['name' => 'Card Shirt One', 'is_featured' => true], 2, $category);
        $this->makeProduct(['name' => 'Card Shirt Two'], 2, $category);

        foreach (["/category/{$category->slug}", '/search?q=Card+Shirt', "/product/{$a->slug}", '/'] as $url) {
            expect(substr_count($this->get($url)->getContent(), 'data-component="product-card"'))->toBeGreaterThan(0, $url);
        }
        foreach (File::allFiles(resource_path('views/storefront')) as $file) {
            expect(File::get($file->getPathname()))->not->toContain('data-component="product-card"');
        }
    });

    it('labels Track Order in the header, the mobile menu and the footer', function () {
        $html = $this->get('/')->getContent();

        expect(substr_count($html, '>Track Order<'))->toBeGreaterThanOrEqual(3);
    });

    it('serves the home page with categories and featured products', function () {
        $c = Category::factory()->create(['name' => 'Panjabi']);
        $this->makeProduct(['name' => 'Home Star', 'is_featured' => true], 2, $c);

        $this->seed(\Database\Seeders\HomepageSeeder::class); // the homepage is CMS data now (spec 17)
        $this->get('/')->assertOk()->assertSee('Shop by category')->assertSee('Panjabi')->assertSee('Home Star');
    });
});

describe('public ceiling (test 14)', function () {
    it('returns 429 once one IP exceeds the ceiling on a catalogue route', function () {
        config(['frabrilike.rate_limits.public-ceiling.ip_max' => 3]);

        foreach (range(1, 3) as $i) {
            $this->get('/products')->assertOk();
        }

        $this->get('/products')->assertStatus(429);
        $this->getJson('/api/catalogue/products')->assertStatus(429);
    });
});

describe('caching headers', function () {
    it('lets only the browser keep an HTML page, and shared caches keep the JSON briefly', function () {
        $this->makeProduct();

        expect($this->get('/products')->headers->get('Cache-Control'))->toContain('private')->not->toContain('public')
            ->and($this->getJson('/api/catalogue/products')->headers->get('Cache-Control'))->toContain('public')->toContain('max-age=60');
    });

    it('refreshes the cached category tree when the catalogue changes', function () {
        $c = Category::factory()->create(['name' => 'Old Name']);
        $this->get('/'); // fills the cache
        $c->update(['name' => 'New Name']);

        $this->get('/')->assertSee('New Name')->assertDontSee('Old Name');
    });
});

describe('stored descriptions are sanitized again on output (security review)', function () {
    it('never prints script or event-handler HTML that reached the table without the admin form', function () {
        $product = $this->makeProduct(['name' => 'Legacy Panjabi']);
        DB::table('products')->where('id', $product->id)->update([
            'description' => '<p>Soft cotton</p><script>alert(1)</script><img src=x onerror=alert(2)><a href="javascript:alert(3)">x</a>',
        ]);

        $html = $this->get("/product/{$product->slug}")->assertOk()->assertSee('Soft cotton', false)->getContent();

        expect($html)->not->toContain('<script>alert(1)')
            ->and($html)->not->toContain('onerror')
            ->and($html)->not->toContain('javascript:alert');
    });
});

describe('Buy Now (phone-width browser test finding)', function () {
    it('is an enabled, wired button for a one-variant in-stock product and points at checkout', function () {
        $product = $this->makeProduct(['name' => 'Buy Now Panjabi']);

        $html = $this->get("/product/{$product->slug}")->assertOk()->getContent();
        preg_match('/<button[^>]*data-action="buy-now"[^>]*>/', $html, $m);

        expect($m)->not->toBeEmpty()
            ->and(preg_match('/\sdisabled[\s>=]/', $m[0]))->toBe(0)
            ->and($m[0])->toContain('x-on:click="buyNow"')
            ->and($m[0])->toContain('data-checkout-url="'.route('checkout').'"');
    });
});
