{{-- CATEGORY_GRID (§13.3, §13.9): category cards from data; 2 columns on a phone, the configured count from md. Receives the data as attributes. --}}
@props(['section'])

@php
    $columns = ['2' => 'md:grid-cols-2', '3' => 'md:grid-cols-3', '4' => 'md:grid-cols-4'][(string) ($section['contentConfig']['columns'] ?? 4)] ?? 'md:grid-cols-4';
    $categories = $section['categories'] ?? [];
@endphp

@if ($categories !== [])
    <section class="mx-auto w-full max-w-page px-lg" @if ($section['title']) aria-labelledby="grid-{{ $section['id'] }}" @endif data-section="category-grid">
        @if ($section['title'] || $section['subtitle'])
            <div>
                @if ($section['title'])
                    <h2 id="grid-{{ $section['id'] }}" class="text-xl font-bold text-text-primary">{{ $section['title'] }}</h2>
                @endif
                @if ($section['subtitle'])
                    <p class="mt-xs text-text-secondary">{{ $section['subtitle'] }}</p>
                @endif
            </div>
        @endif
        <ul class="mt-lg grid grid-cols-2 gap-sm {{ $columns }}">
            @foreach ($categories as $category)
                <li>
                    <a href="{{ route('storefront.category', $category['slug']) }}" class="flex min-h-14 flex-col overflow-hidden rounded border border-border bg-white text-center text-sm font-bold text-text-primary hover:border-primary hover:text-primary">
                        @if ($category['imageUrl'])
                            <img src="{{ $category['imageUrl'] }}" alt="" width="400" height="400" loading="lazy" decoding="async" class="aspect-square w-full bg-surface object-cover">
                        @endif
                        <span class="flex min-h-12 items-center justify-center p-md">{{ $category['name'] }}</span>
                    </a>
                </li>
            @endforeach
        </ul>
    </section>
@endif
