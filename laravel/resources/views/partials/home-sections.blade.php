{{--
    Renders the sections of the homepage, in the order the server gave them (13-homepage-cms §13.8). Shared by the
    public page and the admin preview, so the preview shows exactly what the page will. The view names no section:
    it dispatches on sectionType. $sections is the resolved array; $preview adds a status tag per section.
--}}
@php
    $views = [
        'HERO' => 'hero', 'CATEGORY_GRID' => 'category-grid', 'PRODUCT_CAROUSEL' => 'product-carousel',
        'CAMPAIGN_BANNER' => 'campaign-banner', 'PROMO_BANNER' => 'promo-banner', 'CUSTOM_CONTENT' => 'custom-content',
    ];
    $preview = $preview ?? false;
    // Exactly one <h1>: the first hero that has a title (a campaign hero_content title counts). Otherwise a hidden one.
    $h1Index = null;
    foreach ($sections as $i => $s) {
        if ($s['sectionType'] === 'HERO' && filled(($s['campaign']['heroContent']['title'] ?? null) ?: $s['title'])) {
            $h1Index = $i;
            break;
        }
    }
@endphp

@if ($h1Index === null)
    <h1 class="sr-only">{{ config('site.name') }}</h1>
@endif

<div class="flex flex-col gap-2xl py-2xl">
    @foreach ($sections as $i => $section)
        <div @if ($preview) class="relative" @endif>
            @if ($preview)
                <p class="mx-auto mb-sm max-w-page px-lg">
                    <span class="inline-flex min-h-8 items-center rounded border border-border bg-white px-md text-xs font-semibold text-text-primary">{{ ucfirst(strtolower($section['displayStatus'])) }}</span>
                    <span class="ml-sm text-xs text-text-secondary">{{ str_replace('_', ' ', ucfirst(strtolower($section['sectionType']))) }}@if (! empty($section['empty'])): nothing to show yet, so this is hidden on the live page @endif</span>
                </p>
            @endif
            @if (isset($views[$section['sectionType']]))
                <x-dynamic-component :component="'home.'.$views[$section['sectionType']]" :section="$section" :priority="$i === 0" :heading="$i === $h1Index ? 'h1' : 'h2'" />
            @endif
        </div>
    @endforeach
</div>
