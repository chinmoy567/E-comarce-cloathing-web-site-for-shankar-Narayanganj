<nav aria-label="Account" class="mb-2xl flex flex-wrap gap-sm text-sm">
    @foreach ([
        ['account.home', 'Account'],
        ['account.profile', 'Profile and address'],
        ['account.orders', 'My orders'],
        ['account.wishlist', 'Wishlist'],
        ['account.password.edit', 'Change password'],
    ] as [$route, $label])
        <a href="{{ route($route) }}" @if (request()->routeIs($route)) aria-current="page" @endif
           class="inline-flex min-h-11 items-center rounded border border-border px-lg {{ request()->routeIs($route) ? 'bg-secondary text-white' : 'bg-white text-text-primary hover:bg-surface' }}">{{ $label }}</a>
    @endforeach
</nav>