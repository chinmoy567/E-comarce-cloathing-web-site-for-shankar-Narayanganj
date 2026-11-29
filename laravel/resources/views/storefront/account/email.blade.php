@extends('layouts.storefront')

@section('title', 'Email address')

@push('seo')
    <meta name="robots" content="noindex, nofollow">
@endpush

@section('content')
    <section class="mx-auto w-full max-w-narrow px-lg py-3xl">
        @include('storefront.account._nav')
        <h1 class="text-2xl font-bold text-text-primary">Email address</h1>
        <p class="mt-sm text-sm text-text-secondary">
            @if ($user->email)
                Current: {{ $user->email }}@unless ($user->email_verified_at) (not confirmed)@endunless.
            @else
                You have not added an email address. It is optional, but needed to reset your password by email.
            @endif
            A new address is used only after you open the link we send to it.
        </p>

        <form method="POST" action="{{ route('account.email.request') }}" novalidate x-data="submitOnce" x-on:submit="start"
              class="mt-2xl space-y-lg rounded border border-border bg-white p-lg">
            @csrf
            <x-field name="email" label="New email address" type="email" autocomplete="email" />
            <x-button>Send confirmation link</x-button>
        </form>
    </section>
@endsection