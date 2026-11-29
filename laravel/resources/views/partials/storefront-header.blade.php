<header class="border-b border-border bg-white">
    <div class="mx-auto flex h-14 max-w-page items-center justify-between px-lg">
        <a href="{{ url('/') }}" class="text-xl font-bold tracking-tight text-primary">
            {{ config('site.name') }}
        </a>
        {{-- The only entry point to accounts (02-customer 2). Checkout never links to them. --}}
        <a href="{{ auth('customer')->check() ? route('account.home') : route('auth.login') }}"
           aria-label="{{ auth('customer')->check() ? 'My account' : 'Sign in or create an account' }}"
           class="inline-flex size-11 items-center justify-center rounded text-text-primary hover:bg-surface">
            <svg xmlns="http://www.w3.org/2000/svg" width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="8" r="4"/><path d="M4 21c0-4.4 3.6-8 8-8s8 3.6 8 8"/></svg>
        </a>
    </div>
</header>
@if (session('status') || session('error'))
    <p role="status" class="mx-auto mt-lg w-full max-w-page px-lg text-sm {{ session('error') ? 'text-error' : 'text-text-primary' }}">
        <span class="block rounded border {{ session('error') ? 'border-error' : 'border-success' }} bg-white px-lg py-md">{{ session('error') ?? session('status') }}</span>
    </p>
@endif