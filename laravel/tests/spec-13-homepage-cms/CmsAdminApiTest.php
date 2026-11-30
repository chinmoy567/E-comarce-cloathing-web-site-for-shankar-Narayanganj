<?php

use App\Enums\CmsStatus;
use App\Enums\SectionType;
use App\Models\AuditLog;
use App\Models\Campaign;
use App\Models\Category;
use App\Models\HomepageSection;
use App\Models\User;
use App\Services\Auth\PermissionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\Support\CmsHelpers;
use Tests\Support\ImageHelpers;
use Tests\Support\StaffHelpers;
use Tests\Support\StorefrontHelpers;

/*
| Spec 17 admin side over the real routes, middleware, Form Requests, services and database (ports of the legacy
| contentConfig.validation, homepageSections.* , homepageCms.urlValidation / richTextSanitization / visualThemeConstrained /
| permissions / audit, campaigns.crud, cmsLookups and homepageImages tests). The JSON surface is used so error codes are asserted.
*/

uses(RefreshDatabase::class, StaffHelpers::class, CmsHelpers::class, StorefrontHelpers::class, ImageHelpers::class);

beforeEach(function () {
    $this->resetStorefrontState();
    $this->admin = User::factory()->admin()->create(['must_change_password' => false]);
    $this->manager = User::factory()->create(['created_by' => $this->admin->id, 'must_change_password' => false]);
});

function cmsPost(object $t, string $route, array $body = [], ?User $as = null)
{
    return $t->cmsAs($as)->postJson(route($route), $body);
}

function newSection(object $t, array $override = [])
{
    return cmsPost($t, 'admin.homepage.sections.store', $override + ['section_type' => 'HERO', 'title' => 'Hero']);
}

describe('content_config validation (§13.3)', function () {
    it('accepts a valid shape for every type and stores it', function (string $type, array $extra) {
        if ($type === 'CAMPAIGN_BANNER') {
            $extra['campaign_id'] = Campaign::factory()->create()->id;
        }

        $res = newSection($this, ['section_type' => $type] + $extra)->assertCreated();

        expect($res->json('data.sectionType'))->toBe($type)->and($res->json('data.status'))->toBe('DRAFT');
        $this->assertDatabaseCount('homepage_sections', 1);
    })->with([
        'HERO' => ['HERO', ['content_config' => ['overlayPosition' => 'center']]],
        'CATEGORY_GRID' => ['CATEGORY_GRID', ['content_config' => ['mode' => 'ALL_ACTIVE_TOP_LEVEL', 'columns' => 3]]],
        'PRODUCT_CAROUSEL automatic' => ['PRODUCT_CAROUSEL', ['content_config' => ['mode' => 'AUTOMATIC', 'rule' => 'LATEST', 'limit' => 8]]],
        'PRODUCT_CAROUSEL manual' => ['PRODUCT_CAROUSEL', ['content_config' => ['mode' => 'MANUAL', 'sort' => 'manually_selected']]],
        'CAMPAIGN_BANNER' => ['CAMPAIGN_BANNER', []],
        'PROMO_BANNER' => ['PROMO_BANNER', ['content_config' => ['linkType' => 'COUPON', 'couponCode' => 'EID-25']]],
        'CUSTOM_CONTENT' => ['CUSTOM_CONTENT', ['content_config' => ['body' => '<p>Hello</p>']]],
    ]);

    it('rejects a shape that is wrong for the type, with nothing stored', function (string $type, array $config) {
        newSection($this, ['section_type' => $type, 'content_config' => $config])
            ->assertStatus(400)->assertJsonPath('error.code', 'VALIDATION_ERROR');

        $this->assertDatabaseCount('homepage_sections', 0);
    })->with([
        'grid without a mode' => ['CATEGORY_GRID', ['columns' => 3]],
        'grid with a carousel setting' => ['CATEGORY_GRID', ['mode' => 'MANUAL', 'rule' => 'LATEST']],
        'hero with unknown key' => ['HERO', ['overlayPosition' => 'left', 'script' => 'x']],
        'hero with a key from another type' => ['HERO', ['mode' => 'MANUAL']],
        'bad overlay position' => ['HERO', ['overlayPosition' => 'top']],
        'carousel automatic without a rule' => ['PRODUCT_CAROUSEL', ['mode' => 'AUTOMATIC', 'limit' => 4]],
        'carousel limit too big' => ['PRODUCT_CAROUSEL', ['mode' => 'AUTOMATIC', 'rule' => 'LATEST', 'limit' => 25]],
        'carousel limit zero' => ['PRODUCT_CAROUSEL', ['mode' => 'AUTOMATIC', 'rule' => 'LATEST', 'limit' => 0]],
        'carousel unknown rule' => ['PRODUCT_CAROUSEL', ['mode' => 'AUTOMATIC', 'rule' => 'BEST', 'limit' => 4]],
        'carousel category rule without a category' => ['PRODUCT_CAROUSEL', ['mode' => 'AUTOMATIC', 'rule' => 'CATEGORY', 'limit' => 4]],
        'carousel manual with a rule' => ['PRODUCT_CAROUSEL', ['mode' => 'MANUAL', 'rule' => 'LATEST', 'limit' => 4]],
        'campaign banner with a key' => ['CAMPAIGN_BANNER', ['body' => 'x']],
        'promo with a bad coupon code' => ['PROMO_BANNER', ['couponCode' => '<script>']],
        'custom content without a body' => ['CUSTOM_CONTENT', []],
        'custom content with a non-string body' => ['CUSTOM_CONTENT', ['body' => ['x']]],
    ]);

    it('rejects a campaign banner with no campaign, and a promo linking to a category without choosing one', function () {
        newSection($this, ['section_type' => 'CAMPAIGN_BANNER'])->assertStatus(400)->assertJsonPath('error.details.0.field', 'campaign_id');
        newSection($this, ['section_type' => 'PROMO_BANNER', 'content_config' => ['linkType' => 'CATEGORY']])->assertStatus(400);
    });

    it('rejects an unknown top-level field and an unknown section type', function () {
        newSection($this, ['extra' => 'x'])->assertStatus(400)->assertJsonPath('error.details.0.field', 'extra');
        newSection($this, ['section_type' => 'FOOTER'])->assertStatus(400);
    });
});

describe('section_type is immutable (§13.4)', function () {
    it('refuses a PATCH that names section_type, at the API', function () {
        $id = newSection($this)->json('data.id');

        cmsPatch($this, $id, ['section_type' => 'PROMO_BANNER'])->assertStatus(400)->assertJsonPath('error.code', 'SECTION_TYPE_IMMUTABLE');

        expect(HomepageSection::find($id)->section_type)->toBe(SectionType::HERO);
    });
});

function cmsPatch(object $t, string $id, array $body, ?User $as = null)
{
    return $t->cmsAs($as)->patchJson(route('admin.homepage.sections.update', $id), $body);
}

describe('links, rich text and theme (§13.13)', function () {
    it('rejects javascript:, data: and plain http links with INVALID_URL, and stores nothing', function (string $url) {
        newSection($this, ['cta_label' => 'Go', 'cta_url' => $url])->assertStatus(400)->assertJsonPath('error.code', 'INVALID_URL');

        $this->assertDatabaseCount('homepage_sections', 0);
    })->with(['javascript:alert(1)', 'data:text/html,<script>1</script>', 'http://frabrilike.com/x', '//evil.example/x', 'https://evil.example/x', 'https://user:pw@frabrilike.com/x', 'JAVASCRIPT:alert(1)']);

    it('accepts a relative path and the stores own https address, on every link field', function (string $url) {
        $res = newSection($this, ['cta_label' => 'Go', 'cta_url' => $url, 'desktop_image_url' => $url, 'secondary_cta_label' => 'More', 'secondary_cta_url' => $url])->assertCreated();

        expect($res->json('data.ctaUrl'))->toBe($url);
    })->with(['/category/men', '/products?sort=price_asc', 'https://frabrilike.com/storage/a.webp']);

    it('also rejects a bad image address, and a label without a link', function () {
        newSection($this, ['mobile_image_url' => 'javascript:1'])->assertStatus(400)->assertJsonPath('error.code', 'INVALID_URL');
        newSection($this, ['cta_label' => 'Go'])->assertStatus(400)->assertJsonPath('error.details.0.field', 'cta_url');
    });

    it('strips scripts and event handlers from custom content before it is stored', function () {
        $res = newSection($this, ['section_type' => 'CUSTOM_CONTENT', 'content_config' => [
            'body' => '<p onclick="steal()">Hi</p><script>alert(1)</script><img src=x onerror="alert(1)"><a href="javascript:alert(2)">bad</a><strong>ok</strong>',
        ]])->assertCreated();

        $stored = HomepageSection::find($res->json('data.id'))->content_config['body'];

        expect($stored)->toContain('<strong>ok</strong>')->toContain('Hi')
            ->not->toContain('<script')->not->toContain('onclick')->not->toContain('onerror')->not->toContain('javascript:')->not->toContain('<img');
    });

    it('accepts only a fixed visual theme on a campaign, never CSS or script', function () {
        $ok = cmsPost($this, 'admin.campaigns.store', ['name' => 'Eid', 'visual_theme' => ['accent' => 'PRIMARY', 'treatment' => 'BORDERED']])->assertCreated();
        expect($ok->json('data.visualTheme'))->toBe(['accent' => 'PRIMARY', 'treatment' => 'BORDERED']);

        foreach ([['accent' => 'red; background:url(x)'], ['accent' => '#ff0000'], ['css' => 'body{display:none}'], ['treatment' => '<script>'], ['accent' => 'PRIMARY', 'extra' => 1]] as $theme) {
            cmsPost($this, 'admin.campaigns.store', ['name' => 'Bad', 'visual_theme' => $theme])->assertStatus(400)->assertJsonPath('error.code', 'VALIDATION_ERROR');
        }
        $this->assertDatabaseCount('campaigns', 1);
    });

    it('validates campaign hero content shape and links', function () {
        cmsPost($this, 'admin.campaigns.store', ['name' => 'X', 'hero_content' => ['title' => str_repeat('a', 121)]])->assertStatus(400);
        cmsPost($this, 'admin.campaigns.store', ['name' => 'X', 'hero_content' => ['ctaUrl' => 'javascript:1']])->assertStatus(400)->assertJsonPath('error.code', 'INVALID_URL');
        cmsPost($this, 'admin.campaigns.store', ['name' => 'X', 'hero_content' => ['script' => 'x']])->assertStatus(400);
    });
});

describe('updates, status and the schedule', function () {
    it('publishes, disables and edits a section, and the homepage changes on the next request', function () {
        $id = newSection($this, ['title' => 'Welcome'])->json('data.id');
        expect($this->getJson('/api/homepage')->json('data.sections'))->toBe([]);

        cmsPatch($this, $id, ['status' => 'ACTIVE'])->assertOk()->assertJsonPath('data.displayStatus', 'ACTIVE');
        expect($this->getJson('/api/homepage')->json('data.sections.0.title'))->toBe('Welcome');

        cmsPatch($this, $id, ['title' => 'Welcome back'])->assertOk();
        expect($this->getJson('/api/homepage')->json('data.sections.0.title'))->toBe('Welcome back');

        cmsPatch($this, $id, ['status' => 'DISABLED'])->assertOk()->assertJsonPath('data.displayStatus', 'DISABLED');
        expect($this->getJson('/api/homepage')->json('data.sections'))->toBe([]);
    });

    it('converts times typed in Asia/Dhaka to UTC, rejects an end before the start, and labels a future section SCHEDULED', function () {
        $future = now('Asia/Dhaka')->addDays(3)->format('Y-m-d\TH:i');
        $res = newSection($this, ['status' => 'ACTIVE', 'starts_at' => $future])->assertCreated();

        expect($res->json('data.displayStatus'))->toBe('SCHEDULED');
        expect(HomepageSection::find($res->json('data.id'))->starts_at->format('Y-m-d H:i'))
            ->toBe(\Carbon\CarbonImmutable::parse($future, 'Asia/Dhaka')->utc()->format('Y-m-d H:i'));

        newSection($this, ['starts_at' => '2026-12-20T10:00', 'ends_at' => '2026-12-19T10:00'])->assertStatus(400)->assertJsonPath('error.details.0.field', 'ends_at');
    });

    it('validates a content_config sent on update against the stored type, and keeps the old one when none is sent', function () {
        $id = newSection($this, ['section_type' => 'CATEGORY_GRID', 'content_config' => ['mode' => 'ALL_ACTIVE_TOP_LEVEL']])->json('data.id');

        cmsPatch($this, $id, ['content_config' => ['mode' => 'AUTOMATIC']])->assertStatus(400);
        cmsPatch($this, $id, ['title' => 'Shop by category'])->assertOk()->assertJsonPath('data.contentConfig.mode', 'ALL_ACTIVE_TOP_LEVEL');
    });

    it('returns 404 for an unknown section and deletes with its attachments', function () {
        $this->cmsAs()->getJson(route('admin.homepage.sections.show', '7a1bb1f0-2f0e-4c2a-8f7e-1e9b5b3a1111'))->assertNotFound();

        $id = newSection($this, ['section_type' => 'PRODUCT_CAROUSEL', 'content_config' => ['mode' => 'MANUAL']])->json('data.id');
        $product = $this->makeProduct();
        $this->cmsAs()->putJson(route('admin.homepage.sections.products.sync', $id), ['product_ids' => [$product->id]])->assertOk();

        $this->cmsAs()->deleteJson(route('admin.homepage.sections.destroy', $id))->assertOk();

        $this->assertDatabaseCount('homepage_sections', 0);
        $this->assertDatabaseCount('homepage_section_products', 0);
        $this->assertDatabaseHas('products', ['id' => $product->id]);
    });
});

describe('reorder (§13.12)', function () {
    beforeEach(function () {
        $this->ids = collect(['A', 'B', 'C'])->map(fn ($t) => newSection($this, ['title' => $t, 'status' => 'ACTIVE'])->json('data.id'))->all();
    });

    function titles(): array
    {
        return HomepageSection::query()->orderBy('display_order')->pluck('title')->all();
    }

    it('applies the whole order in one request and the homepage follows with no deployment', function () {
        [$a, $b, $c] = $this->ids;
        expect($this->getJson('/api/homepage')->json('data.sections.0.title'))->toBe('A');

        cmsPost($this, 'admin.homepage.sections.reorder', ['section_ids' => [$c, $a, $b]])->assertOk();

        expect(titles())->toBe(['C', 'A', 'B']);
        expect(array_column($this->getJson('/api/homepage')->json('data.sections'), 'title'))->toBe(['C', 'A', 'B']);
    });

    it('rejects a list that misses a section, adds an unknown one or repeats one, and changes nothing', function (callable $bad) {
        $before = titles();

        cmsPost($this, 'admin.homepage.sections.reorder', ['section_ids' => $bad($this->ids)])->assertStatus(400)->assertJsonPath('error.code', 'VALIDATION_ERROR');

        expect(titles())->toBe($before);
    })->with([
        'missing one' => [fn ($ids) => [$ids[2], $ids[0]]],
        'unknown id' => [fn ($ids) => [$ids[2], $ids[0], $ids[1], '7a1bb1f0-2f0e-4c2a-8f7e-1e9b5b3a1111']],
        'swapped for an unknown id' => [fn ($ids) => [$ids[2], $ids[0], '7a1bb1f0-2f0e-4c2a-8f7e-1e9b5b3a1111']],
        'a repeat' => [fn ($ids) => [$ids[0], $ids[0], $ids[1]]],
        'not an id' => [fn ($ids) => ['nope']],
    ]);

    it('rolls the whole reorder back when a write fails part way', function () {
        $before = titles();
        [$a, $b, $c] = $this->ids;
        // The third update is blocked: the first two must not stay applied.
        $writes = 0;
        DB::listen(function ($q) use (&$writes) {
            if (str_starts_with($q->sql, 'update `homepage_sections`') && ++$writes === 3) {
                throw new RuntimeException('connection lost');
            }
        });

        try {
            cmsPost($this, 'admin.homepage.sections.reorder', ['section_ids' => [$c, $b, $a]]);
        } catch (Throwable) {
        }

        expect(titles())->toBe($before);
    });
});

describe('the section limit and attachments', function () {
    it('answers 409 SECTION_LIMIT_REACHED for the 101st section', function () {
        HomepageSection::factory()->count(100)->sequence(fn ($s) => ['display_order' => $s->index])->create();

        newSection($this)->assertStatus(409)->assertJsonPath('error.code', 'SECTION_LIMIT_REACHED');

        $this->assertDatabaseCount('homepage_sections', 100);
    });

    it('lists every section on one page', function () {
        HomepageSection::factory()->count(30)->sequence(fn ($s) => ['display_order' => $s->index])->create();
        $this->forgetGuards();

        $res = $this->asStaff($this->admin)->getJson(route('admin.homepage.sections.index'))->assertOk();

        expect($res->json('data'))->toHaveCount(30)->and($res->json('pagination.pageSize'))->toBe(100);
    });

    it('attaches an ordered product list, converges on a repeat, and refuses a wrong type or an unknown product', function () {
        $carousel = newSection($this, ['section_type' => 'PRODUCT_CAROUSEL', 'content_config' => ['mode' => 'MANUAL']])->json('data.id');
        [$p1, $p2] = [$this->makeProduct(), $this->makeProduct()];

        foreach ([[$p2->id, $p1->id], [$p2->id, $p1->id]] as $ids) {
            $this->cmsAs()->putJson(route('admin.homepage.sections.products.sync', $carousel), ['product_ids' => $ids])->assertOk();
        }
        expect(DB::table('homepage_section_products')->where('section_id', $carousel)->orderBy('display_order')->pluck('product_id')->all())->toBe([$p2->id, $p1->id]);

        $this->forgetGuards();
        $read = $this->asStaff($this->admin)->getJson(route('admin.homepage.sections.products', $carousel))->assertOk();
        expect(array_column($read->json('data'), 'slug'))->toBe([$p2->slug, $p1->slug])
            ->and(array_keys($read->json('data.0')))->toEqualCanonicalizing(['id', 'name', 'slug', 'imageUrl', 'isActive']);

        $this->cmsAs()->putJson(route('admin.homepage.sections.products.sync', $carousel), ['product_ids' => ['7a1bb1f0-2f0e-4c2a-8f7e-1e9b5b3a1111']])->assertStatus(400);

        $hero = newSection($this)->json('data.id');
        $this->cmsAs()->putJson(route('admin.homepage.sections.products.sync', $hero), ['product_ids' => [$p1->id]])->assertStatus(400);

        $this->cmsAs()->putJson(route('admin.homepage.sections.products.sync', $carousel), ['product_ids' => []])->assertOk();
        expect(DB::table('homepage_section_products')->count())->toBe(0);
    });

    it('attaches categories to a grid and products and categories to a campaign', function () {
        $grid = newSection($this, ['section_type' => 'CATEGORY_GRID', 'content_config' => ['mode' => 'MANUAL']])->json('data.id');
        $category = Category::factory()->create();
        $campaign = cmsPost($this, 'admin.campaigns.store', ['name' => 'Eid'])->json('data.id');
        $product = $this->makeProduct();

        $this->cmsAs()->putJson(route('admin.homepage.sections.categories.sync', $grid), ['category_ids' => [$category->id]])->assertOk();
        $this->cmsAs()->putJson(route('admin.campaigns.products.sync', $campaign), ['product_ids' => [$product->id]])->assertOk();
        $this->cmsAs()->putJson(route('admin.campaigns.categories.sync', $campaign), ['category_ids' => [$category->id]])->assertOk();

        expect(DB::table('homepage_section_categories')->count())->toBe(1)->and(DB::table('campaign_products')->count())->toBe(1)->and(DB::table('campaign_categories')->count())->toBe(1);
    });
});

describe('campaigns (§13.7)', function () {
    it('creates with the Active default, lists the sections that use it with a computed status, and slugs the name', function () {
        $res = cmsPost($this, 'admin.campaigns.store', ['name' => 'Eid Collection', 'starts_at' => now('Asia/Dhaka')->addDays(2)->format('Y-m-d\TH:i')])->assertCreated();

        expect($res->json('data.status'))->toBe('ACTIVE')->and($res->json('data.displayStatus'))->toBe('SCHEDULED')->and($res->json('data.slug'))->toBe('eid-collection');

        $banner = newSection($this, ['section_type' => 'CAMPAIGN_BANNER', 'campaign_id' => $res->json('data.id'), 'title' => 'Eid banner'])->assertCreated();
        $this->forgetGuards();
        $list = $this->asStaff($this->admin)->getJson(route('admin.campaigns.index'))->assertOk();

        expect($list->json('data.0.sections'))->toBe([['id' => $banner->json('data.id'), 'title' => 'Eid banner']]);
    });

    it('keeps slugs unique and refuses a duplicate typed slug', function () {
        cmsPost($this, 'admin.campaigns.store', ['name' => 'Eid'])->assertCreated();

        expect(cmsPost($this, 'admin.campaigns.store', ['name' => 'Eid'])->assertCreated()->json('data.slug'))->toBe('eid-2');
        cmsPost($this, 'admin.campaigns.store', ['name' => 'Other', 'slug' => 'eid'])->assertStatus(400)->assertJsonPath('error.details.0.field', 'slug');
    });

    it('keeps the sections when a campaign is deleted, and a banner left without one stops showing', function () {
        $campaign = cmsPost($this, 'admin.campaigns.store', ['name' => 'Eid'])->json('data.id');
        $banner = newSection($this, ['section_type' => 'CAMPAIGN_BANNER', 'campaign_id' => $campaign, 'status' => 'ACTIVE'])->json('data.id');
        expect($this->getJson('/api/homepage')->json('data.sections'))->toHaveCount(1);

        $this->cmsAs()->deleteJson(route('admin.campaigns.destroy', $campaign))->assertOk();

        expect(HomepageSection::find($banner)->campaign_id)->toBeNull();
        expect($this->getJson('/api/homepage')->json('data.sections'))->toBe([]);
    });

    it('applies the campaign override to the page metadata once it is saved', function () {
        $campaign = cmsPost($this, 'admin.campaigns.store', ['name' => 'Eid', 'hero_content' => ['title' => 'Eid Mubarak', 'subtitle' => 'Festive wear']])->json('data.id');
        newSection($this, ['campaign_id' => $campaign, 'status' => 'ACTIVE']);

        expect($this->getJson('/api/homepage')->json('data.metadata.title'))->toBe('Eid Mubarak');
    });
});

describe('permissions (§13.14, §5.18)', function () {
    function cmsCalls(object $t, string $sectionId, string $campaignId): array
    {
        $product = '7a1bb1f0-2f0e-4c2a-8f7e-1e9b5b3a1111';

        return [
            'sections.index' => fn () => $t->getJson(route('admin.homepage.sections.index')),
            'sections.store' => fn () => $t->postJson(route('admin.homepage.sections.store'), ['section_type' => 'HERO']),
            'sections.update' => fn () => $t->patchJson(route('admin.homepage.sections.update', $sectionId), ['title' => 'x']),
            'sections.destroy' => fn () => $t->deleteJson(route('admin.homepage.sections.destroy', $sectionId)),
            'sections.reorder' => fn () => $t->postJson(route('admin.homepage.sections.reorder'), ['section_ids' => [$sectionId]]),
            'sections.products' => fn () => $t->putJson(route('admin.homepage.sections.products.sync', $sectionId), ['product_ids' => [$product]]),
            'campaigns.store' => fn () => $t->postJson(route('admin.campaigns.store'), ['name' => 'X']),
            'campaigns.update' => fn () => $t->patchJson(route('admin.campaigns.update', $campaignId), ['name' => 'Y']),
            'campaigns.destroy' => fn () => $t->deleteJson(route('admin.campaigns.destroy', $campaignId)),
            'preview' => fn () => $t->getJson(route('admin.content.homepage.preview')),
            'images' => fn () => $t->postJson(route('admin.homepage.images.store').'?kind=section-desktop'),
            'lookup.products' => fn () => $t->getJson(route('admin.cms.lookups.products')),
            'lookup.categories' => fn () => $t->getJson(route('admin.cms.lookups.categories')),
            'page.builder' => fn () => $t->get(route('admin.content.homepage.index')),
            'page.campaigns' => fn () => $t->get(route('admin.content.campaigns.index')),
        ];
    }

    it('refuses a manager without cms.manage on every route, then allows them once it is granted', function () {
        $section = HomepageSection::factory()->create();
        $campaign = Campaign::factory()->create();

        foreach (cmsCalls($this, $section->id, $campaign->id) as $name => $call) {
            $this->forgetGuards();
            $this->asStaff($this->manager);
            expect($call()->status())->toBe(403, "{$name} must refuse a manager without cms.manage");
        }
        $this->assertDatabaseHas('homepage_sections', ['id' => $section->id, 'title' => $section->title]);

        app(PermissionService::class)->grant($this->manager->id, 'cms.manage', $this->admin->id);
        foreach (['sections.index', 'preview', 'lookup.products', 'lookup.categories', 'page.builder', 'page.campaigns'] as $name) {
            $this->forgetGuards();
            $this->asStaff($this->manager);
            expect(cmsCalls($this, $section->id, $campaign->id)[$name]()->status())->toBe(200, "{$name} must allow a manager with cms.manage");
        }
    });

    it('lets the admin through, and redirects a signed-out visitor to the admin login', function () {
        $section = HomepageSection::factory()->create();
        $this->cmsAs()->getJson(route('admin.homepage.sections.index'))->assertOk();

        $this->forgetGuards();
        $this->get(route('admin.content.homepage.index'))->assertRedirect(route('admin.login'));
        $this->getJson(route('admin.homepage.sections.show', $section->id))->assertUnauthorized();
    });

    it('does not use a new permission key', function () {
        expect(DB::table('permissions')->where('key', 'like', '%homepage%')->orWhere('key', 'like', '%campaign%')->count())->toBe(0);
    });
});

describe('pickers and images', function () {
    it('gives a cms.manage-only manager a minimal paginated product and category lookup', function () {
        app(PermissionService::class)->grant($this->manager->id, 'cms.manage', $this->admin->id);
        $product = $this->makeProduct(['name' => 'Blue Oxford Shirt']);
        $this->makeProduct(['name' => 'Red Cap']);
        $this->asStaff($this->manager);

        $found = $this->getJson(route('admin.cms.lookups.products', ['q' => 'oxford']))->assertOk();
        expect(array_column($found->json('data'), 'slug'))->toBe([$product->slug])
            ->and(array_keys($found->json('data.0')))->toEqualCanonicalizing(['id', 'name', 'slug', 'imageUrl', 'isActive'])
            ->and($found->json('pagination.pageSize'))->toBe(20);

        $this->forgetGuards();
        $this->asStaff($this->manager)->getJson(route('admin.cms.lookups.categories'))->assertOk()->assertJsonPath('data.0.parentId', null);
    });

    it('uploads a banner image through the storage pipeline and returns an absolute https address', function () {
        $this->fakeDisks();
        $this->forgetGuards();

        $res = $this->asStaff($this->admin)->post(route('admin.homepage.images.store').'?kind=section-desktop', ['file' => $this->jpegUpload(1600, 600)], ['Accept' => 'application/json'])->assertCreated();

        expect($res->json('data.url'))->toStartWith('https://frabrilike.com/storage/homepage_section/');
        $this->assertDatabaseHas('storage_objects', ['owner_entity_type' => 'homepage_section', 'bucket' => 'public']);
    });

    it('refuses a file that is not an image, a missing file and an unknown kind', function () {
        $this->fakeDisks();
        $this->forgetGuards();
        $url = fn (string $kind) => route('admin.homepage.images.store').'?kind='.$kind;

        $this->asStaff($this->admin)->post($url('campaign-hero'), ['file' => $this->upload('notes.jpg', 'this is not an image', 'image/jpeg')], ['Accept' => 'application/json'])->assertStatus(400);
        $this->cmsAs()->postJson($url('campaign-hero'))->assertStatus(400)->assertJsonPath('error.code', 'FILE_REQUIRED');
        $this->cmsAs()->post($url('banner'), ['file' => $this->jpegUpload()], ['Accept' => 'application/json'])->assertStatus(400);
    });
});

describe('audit (§5.15 rule 10)', function () {
    it('writes an audit row naming the actor for every create, update, status change, delete and reorder', function () {
        $a = newSection($this, ['title' => 'A'])->json('data.id');
        $b = newSection($this, ['title' => 'B'])->json('data.id');
        cmsPatch($this, $a, ['title' => 'A2']);
        cmsPatch($this, $a, ['status' => 'ACTIVE']);
        cmsPost($this, 'admin.homepage.sections.reorder', ['section_ids' => [$b, $a]]);
        $this->cmsAs()->deleteJson(route('admin.homepage.sections.destroy', $b));

        $actions = AuditLog::query()->where('entity_type', 'homepage_section')->orderBy('created_at')->pluck('action')->all();
        expect($actions)->toEqualCanonicalizing(['homepage_section_created', 'homepage_section_created', 'homepage_section_updated', 'homepage_section_status_changed', 'homepage_sections_reordered', 'homepage_section_deleted']);
        expect(AuditLog::query()->where('entity_type', 'homepage_section')->where('actor_user_id', '!=', $this->admin->id)->count())->toBe(0);

        $update = AuditLog::query()->where('action', 'homepage_section_updated')->first();
        expect($update->previous_value)->toBe(['title' => 'A'])->and($update->new_value)->toBe(['title' => 'A2']);
    });

    it('audits campaign create, update, delete and attachments, and writes nothing for a failed validation', function () {
        $id = cmsPost($this, 'admin.campaigns.store', ['name' => 'Eid'])->json('data.id');
        $this->cmsAs()->patchJson(route('admin.campaigns.update', $id), ['name' => 'Eid 2'])->assertOk();
        $this->cmsAs()->putJson(route('admin.campaigns.products.sync', $id), ['product_ids' => [$this->makeProduct()->id]])->assertOk();
        $this->cmsAs()->deleteJson(route('admin.campaigns.destroy', $id))->assertOk();
        $before = AuditLog::query()->count();
        newSection($this, ['cta_url' => 'javascript:1', 'cta_label' => 'x'])->assertStatus(400);

        expect(AuditLog::query()->where('entity_type', 'campaign')->pluck('action')->all())
            ->toEqualCanonicalizing(['campaign_created', 'campaign_updated', 'campaign_products_set', 'campaign_deleted']);
        expect(AuditLog::query()->count())->toBe($before);
    });
});
