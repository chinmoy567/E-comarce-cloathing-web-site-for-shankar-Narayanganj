{{--
    Customer storefront shell. Pages: @extends('layouts.storefront'), then
    @section('title'), @section('content'). Per-page SEO tags (<x-seo>, spec 07)
    go in @push('seo'); the Meta Pixel (spec 18) goes in @push('pixel').
    Never pass database or provider configuration, or any secret, to a view.
--}}
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>{{ page_title($__env->yieldContent('title')) }}</title>

    @hasSection('description')
        <meta name="description" content="@yield('description')">
    @endif
    @stack('seo')

    @vite(['resources/css/app.css', 'resources/js/app.js'])
    @stack('pixel')
</head>
<body class="flex min-h-screen flex-col bg-background">
    <a href="#main" class="sr-only focus:not-sr-only focus:absolute focus:left-lg focus:top-lg focus:rounded focus:bg-white focus:px-lg focus:py-sm">Skip to content</a>

    @include('partials.storefront-header')

    <main id="main" class="flex-1">
        @yield('content')
    </main>

    @include('partials.storefront-footer')
</body>
</html>
