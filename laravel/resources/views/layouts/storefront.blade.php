{{--
    Customer storefront shell. Pages: @extends('layouts.storefront'), then
    @section('title'), @section('content'). Per-page SEO tags (<x-seo>, spec 07)
    go in @push('seo'). The Meta Pixel (spec 18) is loaded by <x-meta-pixel> below; admin pages never include it.
    Never pass database or provider configuration, or any secret, to a view.
--}}
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    {{-- @section('title', $x) is already escaped once; decode it so {{ }} does not escape it twice (Men&#039;s). --}}
    <title>{{ page_title(html_entity_decode($__env->yieldContent('title'), ENT_QUOTES)) }}</title>

    @stack('seo')

    @vite(['resources/css/app.css', 'resources/js/app.js'])
    <x-meta-pixel />
</head>
<body class="flex min-h-screen flex-col bg-background pb-14 md:pb-0">
    <a href="#main" class="sr-only focus:not-sr-only focus:absolute focus:left-lg focus:top-lg focus:rounded focus:bg-white focus:px-lg focus:py-sm">Skip to content</a>

    {{-- Units in the visitor's cart, read once per page (never creates a cart). --}}
    @php($cartBadge = app(\App\Services\Cart\CartService::class)->badge(request()))

    @include('partials.storefront-header')

    <main id="main" class="flex-1">
        @yield('content')
    </main>

    @include('partials.storefront-footer')
</body>
</html>
