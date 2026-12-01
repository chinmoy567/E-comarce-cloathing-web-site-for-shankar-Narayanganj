@php
    $navCategories = app(\App\Services\Catalogue\PublicProductService::class)->categoryTree();
@endphp
<header class="sticky top-0 z-30 border-b border-border bg-white" x-data="navDrawer" x-on:keydown.escape.window="close">
    <div class="mx-auto flex h-14 max-w-page items-center gap-sm px-lg">
        <button type="button" class="inline-flex size-11 items-center justify-center rounded text-text-primary hover:bg-surface md:hidden"
                aria-label="Open menu" aria-controls="nav-drawer" x-bind:aria-expanded="open" x-on:click="toggle">
            <svg xmlns="http://www.w3.org/2000/svg" width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" aria-hidden="true"><path d="M4 6h16M4 12h16M4 18h16"/></svg>
        </button>

        <a href="{{ route('home') }}" class="text-xl font-bold tracking-tight text-primary max-md:inline-flex max-md:min-h-[44px] max-md:items-center">{{ config('site.name') }}</a>

        <nav aria-label="Main" class="ml-2xl hidden items-center gap-lg text-sm font-semibold md:flex">
            <a href="{{ route('storefront.products') }}" class="text-text-primary hover:text-primary">Shop</a>
            @foreach (array_slice($navCategories, 0, 5) as $category)
                <a href="{{ route('storefront.category', $category['slug']) }}" class="text-text-primary hover:text-primary">{{ $category['name'] }}</a>
            @endforeach
            <a href="{{ route('storefront.track-order') }}" class="text-text-primary hover:text-primary">Track Order</a>
        </nav>

        <form action="{{ route('storefront.search') }}" method="GET" role="search" class="ml-auto hidden w-64 md:block md:mr-sm">
            <label for="header-search" class="sr-only">Search products</label>
            <input id="header-search" name="q" type="search" minlength="2" maxlength="100" placeholder="Search products" value="{{ request()->routeIs('storefront.search') ? request('q') : '' }}"
                   class="block min-h-11 w-full rounded border border-border px-md text-sm focus:border-2 focus:border-primary focus:outline-none">
        </form>

        <a href="{{ route('cart') }}" aria-label="Cart"
           class="relative ml-auto inline-flex size-11 items-center justify-center rounded text-text-primary hover:bg-surface md:ml-0">
            <svg xmlns="http://www.w3.org/2000/svg" width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M3 4h2l2.4 11h10.2L20 7H6"/><circle cx="9" cy="19.5" r="1.25"/><circle cx="17" cy="19.5" r="1.25"/></svg>
            <x-cart-badge :count="$cartBadge['count'] ?? 0" :version="$cartBadge['version'] ?? 0" />
        </a>

        {{-- The only entry point to accounts (02-customer 2). Checkout never links to them. --}}
        <a href="{{ auth('customer')->check() ? route('account.home') : route('auth.login') }}"
           aria-label="{{ auth('customer')->check() ? 'My account' : 'Sign in or create an account' }}"
           class="inline-flex size-11 items-center justify-center rounded text-text-primary hover:bg-surface">
            <svg xmlns="http://www.w3.org/2000/svg" width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="8" r="4"/><path d="M4 21c0-4.4 3.6-8 8-8s8 3.6 8 8"/></svg>
        </a>
    </div>

    {{-- Mobile drawer: 80% of the viewport, categories, Track Order. --}}
    <div x-show="open" x-cloak class="fixed inset-0 z-40 md:hidden">
        <div class="absolute inset-0 bg-secondary/50" x-on:click="close"></div>
        <nav id="nav-drawer" aria-label="Menu" class="absolute inset-y-0 left-0 flex w-4/5 flex-col overflow-y-auto bg-white p-lg">
            <div class="flex items-center justify-between">
                <span class="text-lg font-bold text-primary">{{ config('site.name') }}</span>
                <button type="button" class="inline-flex size-11 items-center justify-center rounded hover:bg-surface" aria-label="Close menu" x-on:click="close">
                    <svg xmlns="http://www.w3.org/2000/svg" width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" aria-hidden="true"><path d="M6 6l12 12M18 6L6 18"/></svg>
                </button>
            </div>
            <a href="{{ route('storefront.products') }}" class="mt-lg block min-h-11 py-md font-semibold text-text-primary">All products</a>
            @foreach ($navCategories as $category)
                <a href="{{ route('storefront.category', $category['slug']) }}" class="block min-h-11 py-md font-semibold text-text-primary">{{ $category['name'] }}</a>
                @foreach ($category['children'] as $child)
                    <a href="{{ route('storefront.category', $child['slug']) }}" class="block min-h-11 py-md pl-lg text-sm text-text-secondary">{{ $child['name'] }}</a>
                @endforeach
            @endforeach
            <div class="mt-lg border-t border-border pt-lg">
                <a href="{{ route('storefront.track-order') }}" class="block min-h-11 py-md font-semibold text-text-primary">Track Order</a>
                <a href="{{ auth('customer')->check() ? route('account.home') : route('auth.login') }}" class="block min-h-11 py-md font-semibold text-text-primary">{{ auth('customer')->check() ? 'My account' : 'Sign in' }}</a>
            </div>
        </nav>
    </div>
</header>
@if (session('status') || session('error'))
    <p role="status" class="mx-auto mt-lg w-full max-w-page px-lg text-sm {{ session('error') ? 'text-error' : 'text-text-primary' }}">
        <span class="block rounded border {{ session('error') ? 'border-error' : 'border-success' }} bg-white px-lg py-md">{{ session('error') ?? session('status') }}</span>
    </p>
@endif
