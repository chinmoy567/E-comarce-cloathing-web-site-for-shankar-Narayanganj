{{--
    The one head component for every public page (spec 07, seo skill, spec 23 §8). The <title> itself is
    rendered by the layout from @section('title'); this adds the description, canonical URL, Open Graph,
    Twitter card, robots and JSON-LD. The canonical URL is always on the canonical origin (APP_URL), never
    the request host, and never carries tracking parameters.
    Usage:  @push('seo') <x-seo :title="$t" :description="$d" :canonical="$url" :image="$img" :json-ld="$ld" /> @endpush
--}}
@props([
    'title' => null,
    'description' => null,
    'canonical' => null,
    'image' => null,
    'type' => 'website',
    'noindex' => false,
    'jsonLd' => [],
])

@php
    $path = trim(request()->path(), '/');
    $canonicalUrl = $canonical ?? site_url($path);
    $fullTitle = page_title($title);
    $imageUrl = $image ? \App\Support\SiteUrl::absolute($image) : null;
    $description = $description ? \Illuminate\Support\Str::of($description)->stripTags()->squish()->limit(300)->toString() : null;
@endphp

@if ($description)
    <meta name="description" content="{{ $description }}">
    <meta property="og:description" content="{{ $description }}">
    <meta name="twitter:description" content="{{ $description }}">
@endif
<link rel="canonical" href="{{ $canonicalUrl }}">
<meta property="og:site_name" content="{{ config('site.name') }}">
<meta property="og:type" content="{{ $type }}">
<meta property="og:title" content="{{ $fullTitle }}">
<meta property="og:url" content="{{ $canonicalUrl }}">
@if ($imageUrl)
    <meta property="og:image" content="{{ $imageUrl }}">
@endif
<meta name="twitter:card" content="{{ $imageUrl ? 'summary_large_image' : 'summary' }}">
<meta name="twitter:title" content="{{ $fullTitle }}">
@if ($imageUrl)
    <meta name="twitter:image" content="{{ $imageUrl }}">
@endif
@if ($noindex)
    <meta name="robots" content="noindex, follow">
@endif
@foreach ($jsonLd as $block)
    <script type="application/ld+json" nonce="{{ \Illuminate\Support\Facades\Vite::cspNonce() }}">{!! json_encode($block, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) !!}</script>
@endforeach
