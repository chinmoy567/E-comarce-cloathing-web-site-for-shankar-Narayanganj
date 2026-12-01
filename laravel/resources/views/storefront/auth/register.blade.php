@extends('layouts.storefront')

@section('title', 'Sign Up')

@push('seo')
    <x-seo title="Sign Up" description="Create a new Frabrilike account" :canonical="site_url('auth/register')" />
    <meta name="robots" content="noindex, nofollow">
@endpush

@section('content')
    <section class="mx-auto w-full max-w-narrow px-lg py-3xl">
        <h1 class="text-2xl font-bold text-text-primary">Create an account</h1>
        <p class="mt-sm text-sm text-text-secondary">Optional. It lets you keep your delivery details and see your orders. You never need an account to place an order.</p>

        <form method="POST" action="{{ route('auth.register.store') }}" novalidate x-data="submitOnce" x-on:submit="start"
              class="mt-2xl space-y-lg rounded border border-border bg-white p-lg">
            @csrf
            <x-field name="phone_number" label="Mobile number" type="tel" inputmode="numeric" autocomplete="username" maxlength="32" hint="For example 01712345678" />
            <x-field name="password" label="Password" type="password" autocomplete="new-password"
                     :hint="'At least '.config('frabrilike.password.min_length').' characters, with a letter and a number.'" />
            <x-field name="password_confirmation" label="Confirm password" type="password" autocomplete="new-password" />
            <x-button>Create account</x-button>
        </form>

        <p class="mt-lg text-sm text-text-secondary">Already have an account? <a class="inline-flex min-h-11 items-center text-primary underline" href="{{ route('auth.login') }}">Sign in</a></p>
        <p class="text-sm text-text-secondary">Ordered before with this number? <a class="inline-flex min-h-11 items-center text-primary underline" href="{{ route('auth.claim') }}">Claim your past orders</a></p>
    </section>
@endsection