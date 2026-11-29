{{--
    Admin/Manager back-office shell. Pages: @extends('layouts.admin').
    Navigation and access checks arrive with spec 03; hiding a link here is never
    the permission check (RBAC is enforced by middleware, gates and policies).
--}}
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <meta name="robots" content="noindex, nofollow">
    @php($pageTitle = $__env->yieldContent('title'))
    <title>{{ page_title($pageTitle !== '' ? $pageTitle.' · Admin' : 'Admin') }}</title>

    @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>
<body class="min-h-screen bg-surface">
    <header class="border-b border-border bg-secondary">
        <div class="flex h-14 items-center justify-between px-lg">
            <span class="text-lg font-semibold text-white">{{ config('site.name') }} Admin</span>
        </div>
    </header>

    <main id="main" class="mx-auto max-w-page px-lg py-2xl">
        @yield('content')
    </main>
</body>
</html>
