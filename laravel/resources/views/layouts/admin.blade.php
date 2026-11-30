{{--
    Admin/Manager back-office shell. Pages: @extends('layouts.admin').
    Links are shown with @can so staff only see what they may use, but that is
    clarity, not security: every route is guarded by auth:admin and can:<key>
    middleware, and a direct URL to a forbidden page is refused.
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
    <a href="#main" class="sr-only focus:not-sr-only focus:absolute focus:left-lg focus:top-sm focus:rounded focus:bg-white focus:px-lg focus:py-sm">Skip to content</a>

    <header class="border-b border-border bg-secondary">
        <div class="mx-auto flex min-h-14 max-w-page flex-wrap items-center justify-between gap-x-lg gap-y-sm px-lg py-sm">
            <a href="{{ auth('admin')->check() ? route('admin.dashboard') : route('admin.login') }}" class="inline-flex min-h-11 items-center text-lg font-semibold text-white">
                {{ config('site.name') }} Admin
            </a>

            @auth('admin')
                <nav aria-label="Back office" class="flex flex-wrap items-center gap-x-lg gap-y-xs text-sm">
                    @unless(auth('admin')->user()->must_change_password)
                        <a href="{{ route('admin.dashboard') }}" class="inline-flex min-h-11 items-center text-white hover:underline">Dashboard</a>
                        @can('order.view')
                            <a href="{{ route('admin.orders.index') }}" class="inline-flex min-h-11 items-center text-white hover:underline">Orders</a>
                        @endcan
                        @can('customer.view')
                            <a href="{{ route('admin.customers.index') }}" class="inline-flex min-h-11 items-center text-white hover:underline">Customers</a>
                        @endcan
                        @can('product.update')
                            <a href="{{ route('admin.catalogue.products.index') }}" class="inline-flex min-h-11 items-center text-white hover:underline">Products</a>
                        @endcan
                        @can('category.manage')
                            <a href="{{ route('admin.catalogue.categories.index') }}" class="inline-flex min-h-11 items-center text-white hover:underline">Categories</a>
                        @endcan
                        @can('product.attribute.manage')
                            <a href="{{ route('admin.catalogue.attributes.index') }}" class="inline-flex min-h-11 items-center text-white hover:underline">Sizes &amp; colours</a>
                        @endcan
                        @can('analytics.view')
                            <a href="{{ route('admin.reports.home') }}" class="inline-flex min-h-11 items-center text-white hover:underline">Reports</a>
                        @endcan
                        @can('coupon.view')
                            <a href="{{ route('admin.coupons.index') }}" class="inline-flex min-h-11 items-center text-white hover:underline">Coupons</a>
                        @endcan
                        @can('cms.manage')
                            <a href="{{ route('admin.content.homepage.index') }}" class="inline-flex min-h-11 items-center text-white hover:underline">Homepage</a>
                            <a href="{{ route('admin.content.campaigns.index') }}" class="inline-flex min-h-11 items-center text-white hover:underline">Campaigns</a>
                        @endcan
                        @can('system.configure')
                            <a href="{{ route('admin.shipping.index') }}" class="inline-flex min-h-11 items-center text-white hover:underline">Shipping</a>
                            <a href="{{ route('admin.meta-tracking.page') }}" class="inline-flex min-h-11 items-center text-white hover:underline">Meta Tracking</a>
                        @endcan
                        @can('courier.manage')
                            <a href="{{ route('admin.couriers.settings') }}" class="inline-flex min-h-11 items-center text-white hover:underline">Couriers</a>
                        @endcan
                        @can('user.manager.create')
                            <a href="{{ route('admin.managers.index') }}" class="inline-flex min-h-11 items-center text-white hover:underline">Managers</a>
                        @endcan
                        @can('audit.view')
                            <a href="{{ route('admin.audit-logs.index') }}" class="inline-flex min-h-11 items-center text-white hover:underline">Audit log</a>
                        @endcan
                    @endunless
                    <a href="{{ route('admin.password.edit') }}" class="inline-flex min-h-11 items-center text-white hover:underline">Change password</a>
                    <span class="text-text-tertiary">{{ $currentStaff['userIdentifier'] ?? '' }} ({{ ucfirst(strtolower($currentStaff['role'] ?? '')) }})</span>
                    <form method="POST" action="{{ route('admin.logout') }}">
                        @csrf
                        <button type="submit" class="inline-flex min-h-11 items-center rounded border border-white px-lg text-white hover:bg-white hover:text-secondary">Sign out</button>
                    </form>
                </nav>
            @endauth
        </div>
    </header>

    <main id="main" class="mx-auto max-w-page px-lg py-2xl">
        @if (session('status'))
            <p role="status" class="mb-lg rounded border border-success bg-white px-lg py-md text-sm text-text-primary">{{ session('status') }}</p>
        @endif

        @error('catalogue')
            <p role="alert" class="mb-lg rounded border-2 border-error bg-white px-lg py-md text-sm text-error">{{ $message }}</p>
        @enderror

        @yield('content')
    </main>
</body>
</html>
