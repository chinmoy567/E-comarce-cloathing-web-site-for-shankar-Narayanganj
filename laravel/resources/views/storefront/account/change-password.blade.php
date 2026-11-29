@extends('layouts.storefront')

@section('title', 'Change password')

@push('seo')
    <meta name="robots" content="noindex, nofollow">
@endpush

@section('content')
    <section class="mx-auto w-full max-w-narrow px-lg py-3xl">
        @include('storefront.account._nav')
        <h1 class="text-2xl font-bold text-text-primary">Change password</h1>
        <p class="mt-sm text-sm text-text-secondary">You will be signed out of your other devices.</p>

        <form method="POST" action="{{ route('account.password.update') }}" novalidate x-data="submitOnce" x-on:submit="start"
              class="mt-2xl space-y-lg rounded border border-border bg-white p-lg">
            @csrf
            <x-field name="current_password" label="Current password" type="password" autocomplete="current-password" />
            <x-field name="new_password" label="New password" type="password" autocomplete="new-password"
                     :hint="'At least '.config('frabrilike.password.min_length').' characters, with a letter and a number.'" />
            <x-field name="new_password_confirmation" label="Confirm new password" type="password" autocomplete="new-password" />
            <x-button>Save new password</x-button>
        </form>
    </section>
@endsection