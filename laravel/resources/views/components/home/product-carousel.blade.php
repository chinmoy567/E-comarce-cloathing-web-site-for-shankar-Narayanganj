{{--
    PRODUCT_CAROUSEL (§13.3, §13.9). Renders the one shared <x-product-card> for each product (never a copy of it);
    the products arrive already resolved and customer-safe. 2 columns on a phone, 4 from lg. An empty list renders nothing.
--}}
@props(['section', 'priority' => false])

@php
    $products = $section['products'] ?? [];
    $ctaUrl = cms_link($section['ctaUrl']);
@endphp

@if ($products !== [])
    <section class="mx-auto w-full max-w-page px-lg" @if ($section['title']) aria-labelledby="carousel-{{ $section['id'] }}" @endif data-section="product-carousel">
        @if ($section['title'] || $section['subtitle'] || ($section['ctaLabel'] && $ctaUrl))
            <div class="flex flex-wrap items-baseline justify-between gap-md">
                <div>
                    @if ($section['title'])
                        <h2 id="carousel-{{ $section['id'] }}" class="text-xl font-bold text-text-primary">{{ $section['title'] }}</h2>
                    @endif
                    @if ($section['subtitle'])
                        <p class="mt-xs text-text-secondary">{{ $section['subtitle'] }}</p>
                    @endif
                </div>
                @if ($section['ctaLabel'] && $ctaUrl)
                    <a href="{{ $ctaUrl }}" @if (str_starts_with($ctaUrl, 'https://')) rel="noopener noreferrer" @endif class="inline-flex min-h-11 items-center text-sm font-semibold text-primary hover:underline">{{ $section['ctaLabel'] }}</a>
                @endif
            </div>
        @endif
        <ul class="mt-lg grid grid-cols-2 gap-sm md:grid-cols-3 lg:grid-cols-4">
            @foreach ($products as $product)
                <li class="min-w-0"><x-product-card :product="$product" :eager="$priority && $loop->index < 2" /></li>
            @endforeach
        </ul>
    </section>
@endif
