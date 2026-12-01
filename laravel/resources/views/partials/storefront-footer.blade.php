<footer class="border-t border-border bg-surface">
    <div class="mx-auto flex max-w-page flex-col gap-lg px-lg py-2xl text-sm text-text-secondary md:flex-row md:items-center md:justify-between">
        <p>&copy; {{ now('Asia/Dhaka')->year }} {{ config('site.name') }} &middot; {{ config('site.domain') }}</p>
        <nav aria-label="Footer" class="flex flex-wrap gap-x-lg gap-y-sm font-semibold">
            <a href="{{ route('storefront.products') }}" class="hover:text-primary max-md:inline-flex max-md:min-h-[44px] max-md:items-center">All products</a>
            <a href="{{ route('storefront.track-order') }}" class="hover:text-primary max-md:inline-flex max-md:min-h-[44px] max-md:items-center">Track Order</a>
        </nav>
    </div>
</footer>

{{-- Mobile bottom tabs (56px). --}}
<nav aria-label="Quick links" class="fixed inset-x-0 bottom-0 z-30 border-t border-border bg-white md:hidden">
    <ul class="grid h-14 grid-cols-5 text-xs font-semibold">
        @php
            $tabs = [
                ['Home', route('home'), request()->routeIs('home'), 'M3 11l9-8 9 8M5 10v10h14V10'],
                ['Categories', route('storefront.products'), request()->routeIs('storefront.products', 'storefront.category'), 'M4 4h7v7H4zM13 4h7v7h-7zM4 13h7v7H4zM13 13h7v7h-7z'],
                ['Search', route('storefront.search'), request()->routeIs('storefront.search'), 'M11 4a7 7 0 100 14 7 7 0 000-14zM21 21l-5-5'],
                ['Cart', route('cart'), request()->routeIs('cart'), 'M3 4h2l2.4 11h10.2L20 7H6M9 19.5h.01M17 19.5h.01'],
                ['Account', auth('customer')->check() ? route('account.home') : route('auth.login'), request()->routeIs('account.*', 'auth.*'), 'M12 4a4 4 0 100 8 4 4 0 000-8zM4 21c0-4.4 3.6-8 8-8s8 3.6 8 8'],
            ];
        @endphp
        @foreach ($tabs as [$label, $href, $active, $icon])
            <li>
                <a href="{{ $href }}" @if ($active) aria-current="page" @endif
                   class="flex h-full flex-col items-center justify-center gap-xs {{ $active ? 'text-primary' : 'text-text-secondary' }}">
                    <span class="relative inline-flex">
                        <svg xmlns="http://www.w3.org/2000/svg" width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="{{ $icon }}"/></svg>
                        @if ($label === 'Cart')
                            <x-cart-badge :count="$cartBadge['count'] ?? 0" :version="$cartBadge['version'] ?? 0" />
                        @endif
                    </span>
                    {{ $label }}
                </a>
            </li>
        @endforeach
    </ul>
</nav>
