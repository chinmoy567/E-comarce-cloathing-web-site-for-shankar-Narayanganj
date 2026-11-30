{{-- CAMPAIGN_BANNER (§13.3, §13.9): a full-width banner for the linked campaign. The theme maps to token classes only; no CSS from data. --}}
@props(['section', 'priority' => false])

@php
    $campaign = $section['campaign'];
    $hero = (array) ($campaign['heroContent'] ?? []);
    $title = $section['title'] ?? ($hero['title'] ?? $campaign['name'] ?? null);
    $subtitle = $section['subtitle'] ?? ($hero['subtitle'] ?? null);
    $ctaLabel = $section['ctaLabel'] ?? ($hero['ctaLabel'] ?? null);
    $ctaUrl = cms_link($section['ctaUrl'] ?? ($hero['ctaUrl'] ?? null));
    $desktop = $section['desktopImageUrl'] ?? ($hero['desktopImageUrl'] ?? null);
    $mobile = $section['mobileImageUrl'] ?? ($hero['mobileImageUrl'] ?? null);
    $theme = (array) ($campaign['visualTheme'] ?? []);
    $accent = match ($theme['accent'] ?? null) { 'PRIMARY' => 'border-primary', 'DARK' => 'border-text-primary', 'ACCENT' => 'border-accent', default => 'border-border' };
    $frame = ($theme['treatment'] ?? 'PLAIN') === 'BORDERED' ? 'border-2 '.$accent : 'border border-border';
@endphp

<section class="mx-auto w-full max-w-page px-lg" @if ($title) aria-labelledby="banner-{{ $section['id'] }}" @endif data-section="campaign-banner">
    <div class="overflow-hidden rounded bg-white {{ $frame }}">
        @if ($ctaUrl)
            <a href="{{ $ctaUrl }}" @if (str_starts_with($ctaUrl, 'https://')) rel="noopener noreferrer" @endif class="block" tabindex="-1" aria-hidden="true">
                <x-cms-picture :desktop="$desktop" :mobile="$mobile" alt="" :eager="$priority" :height="400" />
            </a>
        @else
            <x-cms-picture :desktop="$desktop" :mobile="$mobile" alt="" :eager="$priority" :height="400" />
        @endif
        @if ($title || $subtitle || ($ctaLabel && $ctaUrl))
            <div class="flex flex-col gap-sm p-lg md:p-2xl">
                @if ($title)
                    <h2 id="banner-{{ $section['id'] }}" class="text-xl font-bold text-text-primary">{{ $title }}</h2>
                @endif
                @if ($subtitle)
                    <p class="text-text-secondary">{{ $subtitle }}</p>
                @endif
                @if ($ctaLabel && $ctaUrl)
                    <a href="{{ $ctaUrl }}" @if (str_starts_with($ctaUrl, 'https://')) rel="noopener noreferrer" @endif class="inline-flex min-h-12 w-full items-center justify-center rounded bg-primary px-2xl font-semibold text-white hover:bg-primary-hover sm:w-auto sm:self-start">{{ $ctaLabel }}</a>
                @endif
            </div>
        @endif
    </div>
</section>
