{{--
    Per-page SEO tags. Placeholder from spec 01; spec 07 completes it (Open Graph image,
    Twitter card, JSON-LD) per 13-homepage-cms.md §13.15 and the seo skill.
    Usage inside a page:  @push('seo') <x-seo description="..." /> @endpush
    The canonical URL is always on the canonical origin (APP_URL), never the request host.
--}}
@props([
    'description' => null,
    'canonical' => null,
    'noindex' => false,
])

@php
    $path = trim(request()->path(), '/');
    $canonicalUrl = $canonical ?? site_url($path === '' ? '' : $path);
@endphp

@if ($description)
    <meta name="description" content="{{ $description }}">
    <meta property="og:description" content="{{ $description }}">
@endif
<link rel="canonical" href="{{ $canonicalUrl }}">
<meta property="og:site_name" content="{{ config('site.name') }}">
<meta property="og:url" content="{{ $canonicalUrl }}">
@if ($noindex)
    <meta name="robots" content="noindex, nofollow">
@endif
