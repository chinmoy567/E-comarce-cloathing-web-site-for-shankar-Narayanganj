{{-- HERO (13-homepage-cms §13.3, §13.9). A linked campaign's hero_content overrides the section's own fields. Solid text panel, no gradient overlay. --}}
@props(['section', 'priority' => false, 'heading' => 'h2'])

@php
    $hero = (array) ($section['campaign']['heroContent'] ?? []);
    $title = $hero['title'] ?? $section['title'];
    $subtitle = $hero['subtitle'] ?? $section['subtitle'];
    $ctaLabel = $hero['ctaLabel'] ?? $section['ctaLabel'];
    $ctaUrl = cms_link($hero['ctaUrl'] ?? $section['ctaUrl']);
    $desktop = $hero['desktopImageUrl'] ?? $section['desktopImageUrl'];
    $mobile = $hero['mobileImageUrl'] ?? $section['mobileImageUrl'];
    $secondaryLabel = $section['secondaryCtaLabel'];
    $secondaryUrl = cms_link($section['secondaryCtaUrl']);
    $position = $section['contentConfig']['overlayPosition'] ?? 'left';
    $align = ['left' => 'text-left items-start', 'center' => 'text-center items-center', 'right' => 'text-right items-end'][$position] ?? 'text-left items-start';
    $theme = (array) ($section['campaign']['visualTheme'] ?? []);
    $border = match ($theme['accent'] ?? null) { 'PRIMARY' => 'border-primary', 'DARK' => 'border-text-primary', 'ACCENT' => 'border-accent', default => 'border-border' };
    $framed = ($theme['treatment'] ?? 'PLAIN') === 'BORDERED' ? 'border-2 '.$border : 'border border-border';
@endphp

<section class="mx-auto w-full max-w-page px-lg" @if ($title) aria-labelledby="hero-{{ $section['id'] }}" @endif data-section="hero">
    <div class="overflow-hidden rounded bg-white {{ $framed }}">
        <x-cms-picture :desktop="$desktop" :mobile="$mobile" :alt="$title ?? ''" :eager="$priority" />
        @if ($title || $subtitle || ($ctaLabel && $ctaUrl) || ($secondaryLabel && $secondaryUrl))
            <div class="flex flex-col gap-md p-lg md:p-2xl {{ $align }}">
                @if ($title)
                    <{{ $heading }} id="hero-{{ $section['id'] }}" class="text-2xl font-bold text-text-primary">{{ $title }}</{{ $heading }}>
                @endif
                @if ($subtitle)
                    <p class="text-base text-text-secondary">{{ $subtitle }}</p>
                @endif
                @if (($ctaLabel && $ctaUrl) || ($secondaryLabel && $secondaryUrl))
                    <div class="flex w-full flex-col gap-sm sm:w-auto sm:flex-row">
                        @if ($ctaLabel && $ctaUrl)
                            <a href="{{ $ctaUrl }}" @if (str_starts_with($ctaUrl, 'https://')) rel="noopener noreferrer" @endif class="inline-flex min-h-12 w-full items-center justify-center rounded bg-primary px-2xl font-semibold text-white hover:bg-primary-hover sm:w-auto">{{ $ctaLabel }}</a>
                        @endif
                        @if ($secondaryLabel && $secondaryUrl)
                            <a href="{{ $secondaryUrl }}" @if (str_starts_with($secondaryUrl, 'https://')) rel="noopener noreferrer" @endif class="inline-flex min-h-12 w-full items-center justify-center rounded border border-text-primary px-2xl font-semibold text-text-primary hover:bg-surface sm:w-auto">{{ $secondaryLabel }}</a>
                        @endif
                    </div>
                @endif
            </div>
        @endif
    </div>
</section>
