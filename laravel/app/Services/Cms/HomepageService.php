<?php

namespace App\Services\Cms;

use App\Enums\CmsStatus;
use App\Enums\ProductStatus;
use App\Enums\SectionType;
use App\Models\Campaign;
use App\Models\Category;
use App\Models\HomepageSection;
use App\Services\Catalogue\PublicProductService;
use App\Support\SiteUrl;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Builds the homepage in ONE pass (13-homepage-cms §13.8, §13.15): the visible sections in display order, each
 * with its products or categories already resolved. The resolved data is cached for 60 seconds and cleared on
 * every CMS save and every catalogue change; visibility (the schedule) is NEVER cached, it is computed from the
 * server clock on every request (§13.7a).
 *
 * The public method never selects a DRAFT or DISABLED section. Unpublished content comes only from preview(),
 * which is reached through a different, authenticated route (§13.12).
 */
class HomepageService
{
    public const CACHE_KEY = 'storefront.homepage';

    public const CACHE_TTL = 60;

    public function __construct(
        private readonly PublicProductService $catalogue,
        private readonly ProductResolver $products,
    ) {}

    public static function forget(): void
    {
        Cache::forget(self::CACHE_KEY);
    }

    /**
     * @return array{sections: list<array<string, mixed>>, metadata: array{title: ?string, description: ?string, ogImageUrl: ?string}|null}
     */
    public function publicHomepage(?CarbonImmutable $now = null): array
    {
        $now ??= CarbonImmutable::now();
        $visible = [];

        foreach ($this->candidates() as $entry) {
            $own = Visibility::fromParts(CmsStatus::ACTIVE, $this->date($entry['startsAt']), $this->date($entry['endsAt']), $now);
            if (! $own['visible']) {
                continue;
            }
            if ($entry['campaign'] !== null) {
                $c = $entry['campaign'];
                if (! Visibility::fromParts($c['status'], $this->date($c['startsAt']), $this->date($c['endsAt']), $now)['visible']) {
                    continue;
                }
            }
            if ($entry['section']['sectionType'] === SectionType::CAMPAIGN_BANNER->value && $entry['campaign'] === null) {
                continue;
            }
            if ($entry['empty']) { // §13.8: an empty list or grid is omitted, never an empty block
                continue;
            }
            $visible[] = $entry;
        }

        return [
            'sections' => array_map(fn ($e) => $e['section'], $visible),
            'metadata' => $this->metadata($visible),
        ];
    }

    /**
     * The authenticated preview (§13.12): every section whatever its status, each tagged with its computed
     * displayStatus, so the admin sees what will appear once it is live.
     *
     * @return array{sections: list<array<string, mixed>>, metadata: array<string, mixed>|null}
     */
    public function preview(?CarbonImmutable $now = null): array
    {
        $now ??= CarbonImmutable::now();
        $all = $this->resolveAll(onlyActive: false);

        $sections = [];
        $live = [];
        foreach ($all as $entry) {
            $model = $entry['model'];
            $state = Visibility::forSection($model, $model->campaign, $now);
            $payload = $entry['section'];
            $payload['displayStatus'] = $state['displayStatus'];
            $payload['visible'] = $state['visible'];
            $payload['empty'] = $entry['empty'];
            $sections[] = $payload;
            if ($state['visible'] && ! $entry['empty']) {
                $live[] = $entry;
            }
        }

        return ['sections' => $sections, 'metadata' => $this->metadata($live)];
    }

    /**
     * The sections the builder lists, each with its computed label.
     *
     * @return Collection<int, array{model: HomepageSection, visible: bool, displayStatus: string}>
     */
    public function presentAdminList(?CarbonImmutable $now = null): Collection
    {
        $now ??= CarbonImmutable::now();

        return HomepageSection::query()->with('campaign')
            ->orderBy('display_order')->orderBy('id')->get()
            ->map(fn (HomepageSection $s) => ['model' => $s] + Visibility::forSection($s, $s->campaign, $now));
    }

    // ---- internals -------------------------------------------------------------------------

    /** The cached, schedule-free candidates: every ACTIVE-status section with its data resolved. */
    private function candidates(): array
    {
        return Cache::remember(self::CACHE_KEY, self::CACHE_TTL, function () {
            return array_map(fn ($e) => [
                'section' => $e['section'],
                'campaign' => $e['campaign'],
                'empty' => $e['empty'],
                'startsAt' => $e['section']['startsAt'],
                'endsAt' => $e['section']['endsAt'],
            ], $this->resolveAll(onlyActive: true));
        });
    }

    /**
     * @return list<array{model: HomepageSection, section: array<string, mixed>, campaign: array<string, mixed>|null, empty: bool}>
     */
    private function resolveAll(bool $onlyActive): array
    {
        $sections = HomepageSection::query()->with('campaign')
            ->when($onlyActive, fn ($q) => $q->where('status', CmsStatus::ACTIVE->value))
            ->orderBy('display_order')->orderBy('id')->get();

        $ids = $sections->pluck('id')->all();
        $manualProducts = DB::table('homepage_section_products')->whereIn('section_id', $ids)->orderBy('display_order')->get()->groupBy('section_id');
        $manualCategories = DB::table('homepage_section_categories')->whereIn('section_id', $ids)->orderBy('display_order')->get()->groupBy('section_id');

        // One batched lookup for every manually chosen product, then distributed (no query per section).
        $allManual = $manualProducts->flatten(1)->pluck('product_id')->unique()->values()->all();
        $summaries = $this->catalogue->summariesFor($allManual)->keyBy('slug');
        $slugById = $allManual === [] ? [] : DB::table('products')->whereIn('id', $allManual)->pluck('slug', 'id')->all();

        $now = CarbonImmutable::now();
        $out = [];
        foreach ($sections as $section) {
            $payload = $this->base($section);
            $empty = false;

            if ($section->section_type === SectionType::PRODUCT_CAROUSEL) {
                $config = (array) $section->content_config;
                if (($config['mode'] ?? 'MANUAL') === 'AUTOMATIC') {
                    $list = $this->products->automatic($config, $now);
                } else {
                    $list = ($manualProducts[$section->id] ?? collect())->pluck('product_id')
                        ->map(fn ($pid) => $summaries->get($slugById[$pid] ?? ''))->filter()->values();
                }
                $payload['products'] = $list->all();
                $empty = $list->isEmpty();
            } elseif ($section->section_type === SectionType::CATEGORY_GRID) {
                $list = $this->categories((array) $section->content_config, ($manualCategories[$section->id] ?? collect())->pluck('category_id')->all());
                $payload['categories'] = $list;
                $empty = $list === [];
            }

            $out[] = ['model' => $section, 'section' => $payload, 'campaign' => $this->campaignParts($section->campaign), 'empty' => $empty];
        }

        return $out;
    }

    /** @return array<string, mixed> */
    private function base(HomepageSection $s): array
    {
        $campaign = $s->campaign;

        return [
            'id' => $s->id,
            'sectionType' => $s->section_type->value,
            'title' => $s->title,
            'subtitle' => $s->subtitle,
            'ctaLabel' => $s->cta_label,
            'ctaUrl' => $s->cta_url,
            'secondaryCtaLabel' => $s->secondary_cta_label,
            'secondaryCtaUrl' => $s->secondary_cta_url,
            'desktopImageUrl' => $s->desktop_image_url,
            'mobileImageUrl' => $s->mobile_image_url,
            'campaign' => $campaign === null ? null : [
                'name' => $campaign->name,
                'slug' => $campaign->slug,
                'visualTheme' => $campaign->visual_theme,
                'heroContent' => $campaign->hero_content,
            ],
            'contentConfig' => $s->content_config ?? [],
            'startsAt' => $s->starts_at?->toIso8601String(),
            'endsAt' => $s->ends_at?->toIso8601String(),
        ];
    }

    /** @return array<string, mixed>|null */
    private function campaignParts(?Campaign $c): ?array
    {
        return $c === null ? null : [
            'status' => $c->status->value,
            'startsAt' => $c->starts_at?->toIso8601String(),
            'endsAt' => $c->ends_at?->toIso8601String(),
            'heroContent' => $c->hero_content,
        ];
    }

    /**
     * @param  list<string>  $manualIds
     * @return list<array{name: string, slug: string, imageUrl: ?string}>
     */
    private function categories(array $config, array $manualIds): array
    {
        $query = Category::query()->where('status', ProductStatus::ACTIVE->value);

        if (($config['mode'] ?? 'ALL_ACTIVE_TOP_LEVEL') === 'MANUAL') {
            $found = $query->whereIn('id', $manualIds ?: ['-'])->get()->keyBy('id');
            $rows = collect($manualIds)->map(fn ($id) => $found->get($id))->filter();
        } else {
            $rows = $query->whereNull('parent_id')->orderBy('display_order')->orderBy('name')->get();
        }

        return $rows->map(fn (Category $c) => ['name' => $c->name, 'slug' => $c->slug, 'imageUrl' => $c->image_url])->values()->all();
    }

    /**
     * §13.15: the active campaign linked to the lowest-display_order visible section overrides the title and
     * description (spec 17 assumption 5). The og image is used only when it is an https URL (gap 7).
     *
     * @param  list<array{section: array<string, mixed>, campaign: array<string, mixed>|null}>  $visible
     * @return array{title: ?string, description: ?string, ogImageUrl: ?string}|null
     */
    private function metadata(array $visible): ?array
    {
        foreach ($visible as $entry) {
            $hero = $entry['campaign']['heroContent'] ?? null;
            if (! is_array($hero) || (($hero['title'] ?? null) === null && ($hero['subtitle'] ?? null) === null)) {
                continue;
            }
            $image = $hero['desktopImageUrl'] ?? $hero['mobileImageUrl'] ?? null;
            if (is_string($image) && str_starts_with($image, '/')) {
                $image = SiteUrl::absolute($image);
            }

            return [
                'title' => $hero['title'] ?? null,
                'description' => $hero['subtitle'] ?? null,
                'ogImageUrl' => is_string($image) && str_starts_with($image, 'https://') ? $image : null,
            ];
        }

        return null;
    }

    private function date(?string $iso): ?CarbonImmutable
    {
        return $iso === null ? null : CarbonImmutable::parse($iso);
    }
}
