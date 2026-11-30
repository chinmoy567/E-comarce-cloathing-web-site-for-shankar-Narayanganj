@extends('layouts.storefront')

{{--
    The homepage (spec 17). Rendered entirely from CMS sections in the order the server gave them; nothing here
    names a section, category or campaign. Head tags come from the active campaign when it sets them (§13.15).
--}}
@php
    $title = $metadata['title'] ?? 'Clothing and fashion in Bangladesh';
    $description = $metadata['description'] ?? 'Shop clothing and fashion at '.config('site.name').'. Cash on delivery and fast delivery across Bangladesh.';
@endphp

@section('title', $title)

@push('seo')
    <x-seo
        :title="$title"
        :description="$description"
        :image="$metadata['ogImageUrl'] ?? null"
        :canonical="site_url()"
        :json-ld="[
            ['@context' => 'https://schema.org', '@type' => 'Organization', 'name' => config('site.name'), 'url' => site_url()],
            ['@context' => 'https://schema.org', '@type' => 'WebSite', 'name' => config('site.name'), 'url' => site_url(),
                'potentialAction' => ['@type' => 'SearchAction', 'target' => site_url('search').'?q={search_term_string}', 'query-input' => 'required name=search_term_string']],
        ]" />
@endpush

@section('content')
    @if ($sections !== [])
        @include('partials.home-sections', ['sections' => $sections, 'preview' => false])
    @else
        {{-- Nothing published yet (or the CMS data could not be loaded): the latest products, so the page is never blank. Not CMS content. --}}
        <div class="mx-auto max-w-page px-lg py-2xl">
            <h1 class="text-2xl font-bold text-text-primary">{{ config('site.name') }}</h1>
            <p class="mt-sm text-text-secondary">Clothing and fashion, delivered across Bangladesh.</p>
            <section class="mt-3xl" aria-labelledby="home-latest">
                <div class="flex items-baseline justify-between gap-md">
                    <h2 id="home-latest" class="text-lg font-bold text-text-primary">New arrivals</h2>
                    <a href="{{ route('storefront.products') }}" class="inline-flex min-h-11 items-center text-sm font-semibold text-primary hover:underline">View all products</a>
                </div>
                @if ($fallback->isEmpty())
                    <p class="mt-lg rounded border border-border bg-surface p-lg text-text-secondary">New products are on the way. <a href="{{ route('storefront.products') }}" class="font-semibold text-primary hover:underline">Browse all products</a>.</p>
                @else
                    <div class="mt-lg"><x-product-grid :products="$fallback" /></div>
                @endif
            </section>
        </div>
    @endif
@endsection
