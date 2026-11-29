@extends('layouts.storefront')

@section('title', 'Clothing and fashion in Bangladesh')

@push('seo')
    <x-seo
        title="Clothing and fashion in Bangladesh"
        description="Shop clothing and fashion at {{ config('site.name') }}. Cash on delivery and fast delivery across Bangladesh."
        :canonical="site_url()"
        :json-ld="[
            ['@context' => 'https://schema.org', '@type' => 'Organization', 'name' => config('site.name'), 'url' => site_url()],
            ['@context' => 'https://schema.org', '@type' => 'WebSite', 'name' => config('site.name'), 'url' => site_url(),
                'potentialAction' => ['@type' => 'SearchAction', 'target' => site_url('search').'?q={search_term_string}', 'query-input' => 'required name=search_term_string']],
        ]" />
@endpush

@section('content')
    <div class="mx-auto max-w-page px-lg py-2xl">
        <h1 class="text-2xl font-bold text-text-primary">{{ config('site.name') }}</h1>
        <p class="mt-sm text-text-secondary">Clothing and fashion, delivered across Bangladesh.</p>

        @if ($categories !== [])
            <section class="mt-3xl" aria-labelledby="home-categories">
                <h2 id="home-categories" class="text-lg font-bold text-text-primary">Shop by category</h2>
                <ul class="mt-lg grid grid-cols-2 gap-sm md:grid-cols-4">
                    @foreach ($categories as $category)
                        <li>
                            <a href="{{ route('storefront.category', $category['slug']) }}" class="flex min-h-14 items-center justify-center rounded border border-border bg-white p-lg text-center text-sm font-bold text-text-primary hover:border-primary hover:text-primary">{{ $category['name'] }}</a>
                        </li>
                    @endforeach
                </ul>
            </section>
        @endif

        <section class="mt-3xl" aria-labelledby="home-featured">
            <div class="flex items-baseline justify-between gap-md">
                <h2 id="home-featured" class="text-lg font-bold text-text-primary">Featured</h2>
                <a href="{{ route('storefront.products') }}" class="text-sm font-semibold text-primary hover:underline">View all products</a>
            </div>
            @if ($featured->isEmpty())
                <p class="mt-lg rounded border border-border bg-surface p-lg text-text-secondary">New products are on the way. <a href="{{ route('storefront.products') }}" class="font-semibold text-primary hover:underline">Browse all products</a>.</p>
            @else
                <div class="mt-lg"><x-product-grid :products="$featured" /></div>
            @endif
        </section>
    </div>
@endsection
