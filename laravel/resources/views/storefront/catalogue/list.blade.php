@extends('layouts.storefront')

@php
    $page = $products->currentPage();
    $canonicalUrl = site_url(ltrim($path, '/')).($page > 1 ? '?page='.$page : '');
    // A filtered or re-sorted view is a duplicate of the main list: crawlers follow it but do not index it.
    $noindex = $activeFilters > 0 || $sortChanged;
    $title = $heading.($page > 1 ? ' - Page '.$page : '');
@endphp

@section('title', $title)

@push('seo')
    <x-seo :title="$title" :description="$description" :canonical="$canonicalUrl" :noindex="$noindex"
           :json-ld="$category ? [[
                '@context' => 'https://schema.org', '@type' => 'BreadcrumbList',
                'itemListElement' => collect([['name' => 'Home', 'url' => site_url()]])
                    ->concat(collect($breadcrumbs)->map(fn ($c) => ['name' => $c['name'], 'url' => $c['url'] ?? $canonicalUrl]))
                    ->values()->map(fn ($c, $i) => ['@type' => 'ListItem', 'position' => $i + 1, 'name' => $c['name'], 'item' => $c['url']])->all(),
           ]] : []" />
@endpush

@section('content')
    <div class="mx-auto max-w-page px-lg py-lg">
        @if ($category)
            <x-breadcrumbs :items="$breadcrumbs" />
        @endif
        <h1 class="mt-sm text-2xl font-bold text-text-primary">{{ $heading }}</h1>
        @if ($category && filled($category->description))
            <p class="mt-sm max-w-content text-text-secondary">{{ str($category->description)->stripTags()->squish()->limit(300) }}</p>
        @endif

        @if ($errors->catalogue->any())
            <p role="alert" class="mt-lg rounded border border-error bg-white px-lg py-md text-sm text-error">{{ $errors->catalogue->first() }}</p>
        @endif

        <form method="GET" action="{{ url($path) }}" x-data="disclosure" class="mt-lg">
            <div class="flex items-center justify-between gap-sm">
                <button type="button" x-on:click="toggle" x-bind:aria-expanded="open" aria-controls="filter-panel"
                        class="inline-flex min-h-11 items-center gap-sm rounded border border-border bg-white px-lg text-sm font-semibold text-text-primary hover:border-primary">
                    <svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" aria-hidden="true"><path d="M4 6h16M7 12h10M10 18h4"/></svg>
                    Filters @if ($activeFilters > 0)<span class="rounded bg-primary px-sm text-xs text-white">{{ $activeFilters }}</span>@endif
                </button>
                <div class="flex items-center gap-sm">
                    <label for="sort" class="text-sm text-text-secondary">Sort</label>
                    <select id="sort" name="sort" x-on:change="submit" class="min-h-11 rounded border border-border bg-white px-md text-sm focus:border-2 focus:border-primary focus:outline-none">
                        <option value="newest" @selected($filters['sort'] === 'newest')>New</option>
                        <option value="price_asc" @selected($filters['sort'] === 'price_asc')>Price (Low to High)</option>
                        <option value="price_desc" @selected($filters['sort'] === 'price_desc')>Price (High to Low)</option>
                    </select>
                </div>
            </div>

            <div id="filter-panel" x-show="open" @if ($activeFilters === 0) x-cloak @endif class="mt-sm rounded border border-border bg-white p-lg">
                <div class="grid gap-lg md:grid-cols-3">
                    @unless ($category)
                        <div>
                            <label for="category" class="block text-xs font-semibold text-text-primary">Category</label>
                            <select id="category" name="category" class="mt-xs block min-h-11 w-full rounded border border-border bg-white px-md text-base focus:border-2 focus:border-primary focus:outline-none">
                                <option value="">All categories</option>
                                @foreach ($categories as $parent)
                                    <option value="{{ $parent['slug'] }}" @selected(($filters['category'] ?? null) === $parent['slug'])>{{ $parent['name'] }}</option>
                                    @foreach ($parent['children'] as $child)
                                        <option value="{{ $child['slug'] }}" @selected(($filters['category'] ?? null) === $child['slug'])>&mdash; {{ $child['name'] }}</option>
                                    @endforeach
                                @endforeach
                            </select>
                        </div>
                    @endunless
                    <div>
                        <span class="block text-xs font-semibold text-text-primary">Price (৳)</span>
                        <div class="mt-xs flex items-center gap-sm">
                            <label class="sr-only" for="min_price">Minimum price</label>
                            <input id="min_price" name="min_price" type="number" min="0" step="1" inputmode="numeric" placeholder="Min" value="{{ $filters['min_price'] }}" class="block min-h-11 w-full rounded border border-border px-md text-base focus:border-2 focus:border-primary focus:outline-none">
                            <label class="sr-only" for="max_price">Maximum price</label>
                            <input id="max_price" name="max_price" type="number" min="0" step="1" inputmode="numeric" placeholder="Max" value="{{ $filters['max_price'] }}" class="block min-h-11 w-full rounded border border-border px-md text-base focus:border-2 focus:border-primary focus:outline-none">
                        </div>
                    </div>
                    <div class="flex items-end">
                        <label class="inline-flex min-h-11 items-center gap-sm text-sm text-text-primary">
                            <input type="checkbox" name="in_stock_only" value="1" @checked($filters['in_stock_only']) class="size-5 accent-primary">
                            In stock only
                        </label>
                    </div>
                </div>

                @foreach ($facets as $facet)
                    <fieldset class="mt-lg">
                        <legend class="text-xs font-semibold text-text-primary">{{ $facet['name'] }}</legend>
                        <div class="mt-xs flex flex-wrap gap-sm">
                            @foreach ($facet['values'] as $value)
                                <label class="inline-flex min-h-11 min-w-11 cursor-pointer items-center justify-center rounded border border-border px-md text-sm has-[:checked]:border-primary has-[:checked]:bg-primary has-[:checked]:text-white">
                                    <input type="checkbox" name="attribute_value[]" value="{{ $value['id'] }}" @checked(in_array($value['id'], $filters['attribute_value'], true)) class="sr-only">
                                    {{ $value['value'] }}
                                </label>
                            @endforeach
                        </div>
                    </fieldset>
                @endforeach

                <div class="mt-lg flex gap-sm">
                    <button type="submit" class="inline-flex min-h-11 items-center rounded bg-primary px-lg font-semibold text-white hover:bg-primary-hover active:bg-primary-active">Apply filters</button>
                    @if ($activeFilters > 0)
                        <a href="{{ url($path) }}" class="inline-flex min-h-11 items-center rounded border border-border px-lg font-semibold text-text-primary hover:border-primary">Clear filters</a>
                    @endif
                </div>
            </div>
        </form>

        @if ($products->isEmpty())
            <div class="mt-2xl rounded border border-border bg-surface p-2xl text-center">
                <p class="font-semibold text-text-primary">No products found</p>
                <p class="mt-sm text-sm text-text-secondary">Try different filters, or browse everything we have.</p>
                <a href="{{ $activeFilters > 0 || $sortChanged ? url($path) : route('storefront.products') }}" class="mt-lg inline-flex min-h-11 items-center rounded border border-primary px-lg font-semibold text-primary hover:bg-primary hover:text-white">{{ $activeFilters > 0 ? 'Clear filters' : 'View all products' }}</a>
            </div>
        @else
            <p class="mt-lg text-sm text-text-secondary">{{ $products->total() }} {{ \Illuminate\Support\Str::plural('product', $products->total()) }}</p>
            <div class="mt-sm"><x-product-grid :products="$products->items()" /></div>
            {{ $products->links('partials.pagination') }}
        @endif
    </div>
@endsection
