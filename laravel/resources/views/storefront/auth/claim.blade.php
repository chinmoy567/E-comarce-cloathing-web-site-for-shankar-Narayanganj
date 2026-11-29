@extends('layouts.storefront')

@section('title', 'Claim your past orders')

@push('seo')
    <meta name="robots" content="noindex, nofollow">
@endpush

@section('content')
    <section class="mx-auto w-full max-w-narrow px-lg py-3xl">
        <h1 class="text-2xl font-bold text-text-primary">Claim your past orders</h1>
        <p class="mt-sm text-sm text-text-secondary">Ordered before without an account? Enter the same mobile number and one of your Order Numbers (it is on your order confirmation and courier messages), then choose a password. Your past orders will appear in your account.</p>

        <form method="POST" action="{{ route('auth.claim.store') }}" novalidate x-data="submitOnce" x-on:submit="start"
              class="mt-2xl space-y-lg rounded border border-border bg-white p-lg">
            @csrf
            <x-field name="phone_number" label="Mobile number" type="tel" inputmode="numeric" autocomplete="username" maxlength="32" hint="For example 01712345678" />
            <x-field name="order_number" label="Order Number" maxlength="100" />
            <x-field name="password" label="Choose a password" type="password" autocomplete="new-password"
                     :hint="'At least '.config('frabrilike.password.min_length').' characters, with a letter and a number.'" />
            <x-field name="password_confirmation" label="Confirm password" type="password" autocomplete="new-password" />
            <x-button>Claim and create account</x-button>
        </form>
    </section>
@endsection