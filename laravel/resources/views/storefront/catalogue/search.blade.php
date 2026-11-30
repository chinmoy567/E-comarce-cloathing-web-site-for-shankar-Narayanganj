@extends('layouts.storefront')

@php
    $title = $term === '' ? 'Search' : 'Search results for '.$term;
@endphp

@section('title', $title)

@push('seo')
    {{-- Search results are thin, duplicate-prone pages: crawlers may follow the links but not index them. --}}
    <x-seo :title="$title" description="Search products at {{ config('site.name') }}." :canonical="site_url('search')" :noindex="true" />
@endpush

@section('content')
    @if ($term !== '')
        <x-track-event :name="\App\Enums\MetaEvent::SEARCH->value" :payload="['searchString' => \Illuminate\Support\Str::limit($term, 200, '')]" />
    @endif
    <div class="mx-auto max-w-page px-lg py-lg">
        <h1 class="text-2xl font-bold text-text-primary">
            @if ($term === '') Search @else Results for &ldquo;{{ $term }}&rdquo; @endif
        </h1>

        <form action="{{ route('storefront.search') }}" method="GET" role="search" class="mt-lg flex gap-sm">
            <label for="search-q" class="sr-only">Search products</label>
            <input id="search-q" name="q" type="search" value="{{ $term }}" minlength="2" maxlength="100" required placeholder="Search products"
                   class="block min-h-11 w-full rounded border border-border px-md text-base focus:border-2 focus:border-primary focus:outline-none">
            <button type="submit" class="inline-flex min-h-11 items-center rounded bg-primary px-lg font-semibold text-white hover:bg-primary-hover active:bg-primary-active">Search</button>
        </form>

        @if ($errors->catalogue->any())
            <p role="alert" class="mt-lg rounded border border-error bg-white px-lg py-md text-sm text-error">{{ $errors->catalogue->first() }}</p>
        @endif

        @if ($products !== null)
            @if ($products->isEmpty())
                <div class="mt-2xl rounded border border-border bg-surface p-2xl">
                    <p class="font-semibold text-text-primary">No products found for &ldquo;{{ $term }}&rdquo;</p>
                    <p class="mt-sm text-sm text-text-secondary">Check the spelling, or browse a category:</p>
                    <ul class="mt-lg flex flex-wrap gap-sm">
                        @foreach ($categories as $category)
                            <li><a href="{{ route('storefront.category', $category['slug']) }}" class="inline-flex min-h-11 items-center rounded border border-border bg-white px-lg text-sm font-semibold text-text-primary hover:border-primary hover:text-primary">{{ $category['name'] }}</a></li>
                        @endforeach
                    </ul>
                </div>
            @else
                <p class="mt-lg text-sm text-text-secondary">{{ $products->total() }} {{ \Illuminate\Support\Str::plural('result', $products->total()) }}</p>
                <div class="mt-sm"><x-product-grid :products="$products->items()" /></div>
                {{ $products->links('partials.pagination') }}
            @endif
        @endif
    </div>
@endsection
