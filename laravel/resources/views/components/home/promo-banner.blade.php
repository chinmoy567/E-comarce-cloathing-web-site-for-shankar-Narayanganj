{{-- PROMO_BANNER (§13.3, §13.9): one link target (ctaUrl). A coupon code is shown as text to copy; no discount is computed or shown (§13.17). --}}
@props(['section', 'priority' => false])

@php
    $url = cms_link($section['ctaUrl']);
    $coupon = $section['contentConfig']['couponCode'] ?? null;
    $hasImage = $section['desktopImageUrl'] || $section['mobileImageUrl'];
@endphp

@if ($section['title'] || $section['subtitle'] || $hasImage || $coupon)
    <section class="mx-auto w-full max-w-page px-lg" @if ($section['title']) aria-labelledby="promo-{{ $section['id'] }}" @endif data-section="promo-banner">
        <div class="overflow-hidden rounded border border-border bg-white">
            <x-cms-picture :desktop="$section['desktopImageUrl']" :mobile="$section['mobileImageUrl']" :alt="$section['title'] ?? ''" :eager="$priority" :height="300" />
            <div class="flex flex-col gap-sm p-lg md:p-2xl">
                @if ($section['title'])
                    <h2 id="promo-{{ $section['id'] }}" class="text-xl font-bold text-text-primary">{{ $section['title'] }}</h2>
                @endif
                @if ($section['subtitle'])
                    <p class="text-text-secondary">{{ $section['subtitle'] }}</p>
                @endif
                @if ($coupon)
                    <p class="text-sm text-text-secondary">Use code <strong class="select-all rounded border border-border bg-surface px-sm py-xs font-mono text-text-primary">{{ $coupon }}</strong> at checkout.</p>
                @endif
                @if ($url)
                    <a href="{{ $url }}" @if (str_starts_with($url, 'https://')) rel="noopener noreferrer" @endif class="inline-flex min-h-12 w-full items-center justify-center rounded bg-primary px-2xl font-semibold text-white hover:bg-primary-hover sm:w-auto sm:self-start">{{ $section['ctaLabel'] ?: 'Shop now' }}</a>
                @endif
            </div>
        </div>
    </section>
@endif
