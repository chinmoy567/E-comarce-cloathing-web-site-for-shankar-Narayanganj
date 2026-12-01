@extends('layouts.storefront')

@section('title', 'Login')

@push('seo')
    <x-seo title="Login" description="Log in to your Frabrilike account" :canonical="site_url('auth/login')" />
    <meta name="robots" content="noindex, nofollow">
@endpush

@section('content')
    <section class="mx-auto w-full max-w-narrow px-lg py-3xl">
        <h1 class="text-2xl font-bold text-text-primary">Sign in</h1>
        <p class="mt-sm text-sm text-text-secondary">An account is optional. You can always check out without one.</p>

        <form method="POST" action="{{ route('auth.login.store') }}" novalidate
              x-data="{{ isset($retryAfter) ? 'rateLimited' : 'submitOnce' }}" x-on:submit="start"
              @isset($retryAfter) data-retry-after="{{ (int) $retryAfter }}" @endisset
              class="mt-2xl space-y-lg rounded border border-border bg-white p-lg">
            @csrf
            @error('credentials')
                <p role="alert" class="rounded border border-error px-md py-sm text-sm text-error">{{ $message }}</p>
            @enderror

            <x-field name="phone_number" label="Mobile number" type="tel" inputmode="numeric" autocomplete="username" maxlength="32" hint="For example 01712345678" />
            <x-field name="password" label="Password" type="password" autocomplete="current-password" />

            @isset($retryAfter)
                <p class="text-sm text-text-secondary" x-show="locked" aria-live="polite">You can try again in <span x-text="label"></span>.</p>
            @endisset

            <x-button x-bind:disabled="{{ isset($retryAfter) ? 'blocked' : 'busy' }}">Sign in</x-button>
        </form>

        <p class="mt-lg text-sm"><a class="inline-flex min-h-11 items-center text-primary underline" href="{{ route('auth.forgot') }}">Forgot password?</a></p>
        <p class="text-sm text-text-secondary">New here? <a class="inline-flex min-h-11 items-center text-primary underline" href="{{ route('auth.register') }}">Create an account</a></p>
    </section>
@endsection