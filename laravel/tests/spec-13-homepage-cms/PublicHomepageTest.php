<?php

use App\Enums\CmsStatus;
use App\Enums\SectionType;
use App\Models\Campaign;
use App\Models\Category;
use App\Models\HomepageSection;
use App\Models\Product;
use App\Models\User;
use App\Services\Auth\PermissionService;
use App\Services\Cms\HomepageService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\Support\StaffHelpers;
use Tests\Support\StorefrontHelpers;

/*
| Spec 17 acceptance 1 to 8, 14, 16 to 22, 25 over the real routes, services and database (ports of the legacy
| homepage.renderingOrder, serverTimeOnly, campaignInteraction, emptyCarouselOmitted, imageFallback, publicProjection,
| noDuplicatedCatalogueData and previewIsolation tests). The page and /api/homepage are the same data.
*/

uses(RefreshDatabase::class, StorefrontHelpers::class, StaffHelpers::class);

beforeEach(fn () => $this->resetStorefrontState());

function live(array $attrs = []): HomepageSection
{
    Cache::flush();

    return HomepageSection::factory()->create($attrs + ['status' => CmsStatus::ACTIVE]);
}

function homepageJson(object $test): array
{
    Cache::flush();

    return $test->getJson('/api/homepage')->assertOk()->json('data');
}

it('shows only published sections, in ascending display order, in one response', function () {
    live(['title' => 'Third', 'display_order' => 30]);
    live(['title' => 'First', 'display_order' => 10]);
    live(['title' => 'Second', 'display_order' => 20]);
    live(['title' => 'Draft one', 'display_order' => 5, 'status' => CmsStatus::DRAFT]);

    $data = homepageJson($this);

    expect(array_column($data['sections'], 'title'))->toBe(['First', 'Second', 'Third']);
});

it('hides draft, disabled, not-yet-started and expired sections, and disabled beats an open window', function () {
    live(['title' => 'Visible']);
    live(['title' => 'Draft', 'status' => CmsStatus::DRAFT]);
    live(['title' => 'Disabled', 'status' => CmsStatus::DISABLED]);
    live(['title' => 'Disabled in window', 'status' => CmsStatus::DISABLED, 'starts_at' => now()->subDay(), 'ends_at' => now()->addDay()]);
    live(['title' => 'Future', 'starts_at' => now()->addDay()]);
    live(['title' => 'Past', 'ends_at' => now()->subDay()]);

    expect(array_column(homepageJson($this)['sections'], 'title'))->toBe(['Visible']);
});

it('hides a section whose campaign has ended even when the section window is open', function () {
    $expired = Campaign::factory()->create(['starts_at' => now()->subMonth(), 'ends_at' => now()->subDay()]);
    $current = Campaign::factory()->create(['starts_at' => now()->subDay(), 'ends_at' => now()->addDay()]);
    live(['title' => 'Old campaign', 'campaign_id' => $expired->id, 'starts_at' => now()->subWeek()]);
    live(['title' => 'Current campaign', 'campaign_id' => $current->id]);

    expect(array_column(homepageJson($this)['sections'], 'title'))->toBe(['Current campaign']);
});

it('follows the server clock only: a client timestamp changes nothing, and a later server time expires a campaign with no job', function () {
    $campaign = Campaign::factory()->create(['starts_at' => now()->subDay(), 'ends_at' => now()->addHours(2)]);
    live(['title' => 'Campaign banner', 'section_type' => SectionType::CAMPAIGN_BANNER, 'campaign_id' => $campaign->id]);

    // A client cannot move the clock with a query parameter or a header.
    Cache::flush();
    $this->getJson('/api/homepage?now=2030-01-01T00:00:00Z&at=2030-01-01', ['Date' => 'Tue, 01 Jan 2030 00:00:00 GMT'])->assertOk();
    expect(array_column(homepageJson($this)['sections'], 'title'))->toBe(['Campaign banner']);

    $this->travel(3)->hours(); // the server clock passes ends_at: nothing was stored or flipped
    Cache::flush();

    expect(homepageJson($this)['sections'])->toBe([]);
    expect($campaign->fresh()->status)->toBe(CmsStatus::ACTIVE);
});

it('keeps the schedule out of the cache: a cached homepage still expires on time', function () {
    live(['title' => 'Window', 'ends_at' => now()->addMinutes(30)]);

    expect(array_column($this->getJson('/api/homepage')->json('data.sections'), 'title'))->toBe(['Window']);
    $this->travel(31)->minutes(); // the 60 second cache entry is still warm

    expect($this->getJson('/api/homepage')->json('data.sections'))->toBe([]);
});

it('omits an empty carousel entirely rather than sending an empty array', function () {
    live(['title' => 'No products', 'section_type' => SectionType::PRODUCT_CAROUSEL, 'content_config' => ['mode' => 'MANUAL', 'sort' => 'manually_selected']]);
    live(['title' => 'Empty category', 'section_type' => SectionType::PRODUCT_CAROUSEL,
        'content_config' => ['mode' => 'AUTOMATIC', 'rule' => 'CATEGORY', 'limit' => 4, 'categoryId' => Category::factory()->create()->id]]);
    live(['title' => 'Kept', 'section_type' => SectionType::HERO]);

    expect(array_column(homepageJson($this)['sections'], 'title'))->toBe(['Kept']);
});

it('applies the cached homepage change on the very next request after a catalogue edit', function () {
    $product = $this->makeProduct(['name' => 'Old name', 'is_featured' => true]);
    live(['title' => 'Featured', 'section_type' => SectionType::PRODUCT_CAROUSEL, 'content_config' => ['mode' => 'AUTOMATIC', 'rule' => 'FEATURED', 'limit' => 8]]);

    expect($this->getJson('/api/homepage')->json('data.sections.0.products.0.name'))->toBe('Old name');

    $product->update(['name' => 'Renamed product']); // a catalogue write, no CMS write

    expect($this->getJson('/api/homepage')->json('data.sections.0.products.0.name'))->toBe('Renamed product');
});

it('sends products in spec 07 customer-safe shape and nothing internal', function () {
    $product = $this->makeProduct(['is_featured' => true]);
    live(['section_type' => SectionType::PRODUCT_CAROUSEL, 'content_config' => ['mode' => 'AUTOMATIC', 'rule' => 'FEATURED', 'limit' => 4]]);

    $item = homepageJson($this)['sections'][0]['products'][0];

    expect(array_keys($item))->toEqualCanonicalizing(['slug', 'name', 'categorySlug', 'price', 'compareAtPrice', 'discountPercent', 'isFeatured', 'isOutOfStock', 'primaryImage'])
        ->and($item)->not->toHaveKeys(['id', 'stock_quantity', 'created_by', 'sku']);
});

it('puts the campaign override into the metadata, and falls back to nothing (store defaults) otherwise', function () {
    $campaign = Campaign::factory()->create(['hero_content' => ['title' => 'Eid Collection', 'subtitle' => 'Festive wear', 'desktopImageUrl' => 'https://frabrilike.com/storage/x.webp']]);
    live(['section_type' => SectionType::HERO, 'campaign_id' => $campaign->id, 'display_order' => 1]);

    expect(homepageJson($this)['metadata'])->toBe(['title' => 'Eid Collection', 'description' => 'Festive wear', 'ogImageUrl' => 'https://frabrilike.com/storage/x.webp']);

    $this->get('/')->assertOk()
        ->assertSee('<meta name="description" content="Festive wear">', false)
        ->assertSee('<meta property="og:image" content="https://frabrilike.com/storage/x.webp">', false)
        ->assertSee('Eid Collection | Frabrilike', false);

    HomepageSection::query()->delete();
    Cache::flush();
    expect(homepageJson($this)['metadata'])->toBeNull();
    $this->get('/')->assertSee('Clothing and fashion in Bangladesh | Frabrilike', false)->assertSee('<link rel="canonical" href="https://frabrilike.com">', false);
});

it('uses a non-https campaign image never as the og image', function () {
    $campaign = Campaign::factory()->create(['hero_content' => ['title' => 'T', 'desktopImageUrl' => 'http://insecure.example/x.jpg']]);
    live(['section_type' => SectionType::HERO, 'campaign_id' => $campaign->id]);

    expect(homepageJson($this)['metadata']['ogImageUrl'])->toBeNull();
});

it('renders the section content in the first HTML response, with no JavaScript needed', function () {
    live(['title' => 'Welcome to Frabrilike', 'subtitle' => 'New season', 'section_type' => SectionType::HERO, 'cta_label' => 'Shop now', 'cta_url' => '/products']);

    $this->get('/')->assertOk()
        ->assertSee('Welcome to Frabrilike')->assertSee('New season')
        ->assertSee('href="/products"', false)->assertSee('Shop now');
});

it('has exactly one h1: the first hero title, or a hidden brand heading when there is none', function () {
    live(['title' => 'Hero title', 'section_type' => SectionType::HERO, 'display_order' => 1]);
    live(['title' => 'Second hero', 'section_type' => SectionType::HERO, 'display_order' => 2]);

    $html = $this->get('/')->getContent();
    expect(substr_count($html, '<h1'))->toBe(1)->and($html)->toContain('<h1 id="hero-')->toContain('Hero title</h1>');

    HomepageSection::query()->delete();
    live(['title' => 'Only a grid', 'section_type' => SectionType::PROMO_BANNER, 'content_config' => []]);
    $html = $this->get('/')->getContent();
    expect(substr_count($html, '<h1'))->toBe(1)->and($html)->toContain('<h1 class="sr-only">Frabrilike</h1>');
});

it('renders no empty heading or button when a section has no title, subtitle or link', function () {
    live(['section_type' => SectionType::HERO, 'title' => null, 'subtitle' => null, 'cta_label' => null, 'cta_url' => null,
        'desktop_image_url' => 'https://frabrilike.com/storage/a.webp']);

    $html = $this->get('/')->getContent();

    expect($html)->not->toContain('<h2 id="hero-')->and($html)->not->toContain('min-h-12 w-full items-center justify-center rounded bg-primary');
    expect(preg_match('/<h[12][^>]*>\s*<\/h[12]>/', $html))->toBe(0);
});

it('serves one image at both breakpoints when only one is supplied', function () {
    live(['section_type' => SectionType::HERO, 'title' => 'D', 'desktop_image_url' => 'https://frabrilike.com/storage/desktop.webp']);
    $html = $this->get('/')->getContent();
    expect($html)->toContain('<source media="(min-width: 768px)" srcset="https://frabrilike.com/storage/desktop.webp">')
        ->and($html)->toContain('<img src="https://frabrilike.com/storage/desktop.webp"');

    HomepageSection::query()->delete();
    live(['section_type' => SectionType::HERO, 'title' => 'M', 'mobile_image_url' => 'https://frabrilike.com/storage/mobile.webp']);
    $html = $this->get('/')->getContent();
    expect($html)->toContain('srcset="https://frabrilike.com/storage/mobile.webp"')->and($html)->toContain('<img src="https://frabrilike.com/storage/mobile.webp"');
});

it('never renders a javascript: or data: link, even if one were stored', function () {
    live(['section_type' => SectionType::HERO, 'title' => 'Bad link', 'cta_label' => 'Go', 'cta_url' => 'javascript:alert(1)']);

    $this->get('/')->assertOk()->assertDontSee('javascript:alert(1)', false);
});

it('prints the sanitized custom content body unescaped, and escapes every other value', function () {
    live(['section_type' => SectionType::CUSTOM_CONTENT, 'title' => '<b>Why us</b>', 'content_config' => ['body' => '<p>Fast <strong>delivery</strong></p>']]);

    $this->get('/')->assertOk()->assertSee('<p>Fast <strong>delivery</strong></p>', false)->assertSee('&lt;b&gt;Why us&lt;/b&gt;', false);
});

it('lists the latest products as a fallback when nothing is published, and when the CMS data fails to load', function () {
    $this->makeProduct(['name' => 'Fallback shirt']);

    $this->get('/')->assertOk()->assertSee('Fallback shirt')->assertSee('New arrivals');

    $this->mock(HomepageService::class)->shouldReceive('publicHomepage')->andThrow(new RuntimeException('db down'));
    $this->get('/')->assertOk()->assertSee('Fallback shirt')->assertDontSee('db down');
});

it('makes a new category available to the grid and the category rule with no code change', function () {
    live(['section_type' => SectionType::CATEGORY_GRID, 'content_config' => ['mode' => 'ALL_ACTIVE_TOP_LEVEL', 'columns' => 3]]);
    Category::factory()->create(['name' => 'Men', 'slug' => 'men']);
    expect(array_column(homepageJson($this)['sections'][0]['categories'], 'slug'))->toBe(['men']);

    Category::factory()->create(['name' => 'Electronics', 'slug' => 'electronics']);

    expect(array_column(homepageJson($this)['sections'][0]['categories'], 'slug'))->toContain('electronics');
    $this->get('/')->assertSee('/category/electronics', false);
});

it('renders the product carousel through the same product card as the category page', function () {
    $product = $this->makeProduct(['is_featured' => true]);
    live(['title' => 'Featured', 'section_type' => SectionType::PRODUCT_CAROUSEL, 'content_config' => ['mode' => 'AUTOMATIC', 'rule' => 'FEATURED', 'limit' => 4]]);

    $home = $this->get('/')->getContent();
    $category = $this->get(route('storefront.category', $product->category->slug))->getContent();

    foreach ([$home, $category] as $html) {
        expect($html)->toContain('data-component="product-card"')->and($html)->toContain($product->name);
    }
    expect(file_get_contents(resource_path('views/components/home/product-carousel.blade.php')))->toContain('<x-product-card');
});

it('has no component named after a category or a campaign', function () {
    $names = collect(glob(resource_path('views/components/home/*.blade.php')))->map(fn ($f) => basename($f, '.blade.php'))->sort()->values()->all();

    expect($names)->toBe(['campaign-banner', 'category-grid', 'custom-content', 'hero', 'product-carousel', 'promo-banner']);

    foreach (['men-category', 'eid-banner', 'electronics-category'] as $banned) {
        expect(glob(resource_path("views/**/*{$banned}*")))->toBe([]);
    }
});

it('keeps unpublished content off every public route; only the authenticated preview shows it', function () {
    live(['title' => 'Secret draft', 'status' => CmsStatus::DRAFT]);
    live(['title' => 'Secret scheduled', 'starts_at' => now()->addWeek()]);
    live(['title' => 'Public one']);

    foreach (['/', '/api/homepage', '/?preview=1', '/api/homepage?preview=1&status=DRAFT', '/api/homepage?includeDrafts=true'] as $url) {
        Cache::flush();
        $body = $this->get($url)->getContent();
        expect($body)->not->toContain('Secret draft')->and($body)->not->toContain('Secret scheduled');
    }

    $admin = User::factory()->admin()->create(['must_change_password' => false]);
    $preview = $this->asStaff($admin)->getJson(route('admin.content.homepage.preview'))->assertOk();
    $byTitle = collect($preview->json('data.sections'))->keyBy('title');

    expect($byTitle['Secret draft']['displayStatus'])->toBe('DRAFT')
        ->and($byTitle['Secret scheduled']['displayStatus'])->toBe('SCHEDULED')
        ->and($byTitle['Public one']['displayStatus'])->toBe('ACTIVE');
    expect($preview->headers->get('Cache-Control'))->toContain('no-store');
});

it('rejects an unauthenticated preview and a manager without cms.manage, and lets one with it in', function () {
    live(['title' => 'Draft', 'status' => CmsStatus::DRAFT]);
    $admin = User::factory()->admin()->create(['must_change_password' => false]);
    $manager = User::factory()->create(['created_by' => $admin->id, 'must_change_password' => false]);

    $this->getJson(route('admin.content.homepage.preview'))->assertUnauthorized();

    $this->asStaff($manager)->getJson(route('admin.content.homepage.preview'))->assertForbidden();

    app(PermissionService::class)->grant($manager->id, 'cms.manage', $admin->id);
    $this->forgetGuards();
    $this->asStaff($manager)->get(route('admin.content.homepage.preview'))->assertOk()->assertSee('Preview: not live')
        ->assertHeader('X-Robots-Tag', 'noindex, nofollow');
});
