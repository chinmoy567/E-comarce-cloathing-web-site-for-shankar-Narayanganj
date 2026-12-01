@extends('layouts.storefront')

@section('title', 'Forgot Password')

@push('seo')
    <x-seo title="Forgot Password" description="Reset your Frabrilike account password" :canonical="site_url('auth/forgot-password')" />
    <meta name="robots" content="noindex, nofollow">
@endpush

@section('content')
    <section class="mx-auto w-full max-w-narrow px-lg py-3xl">
        <h1 class="text-2xl font-bold text-text-primary">Reset your password</h1>
        <p class="mt-sm text-sm text-text-secondary">Enter the confirmed email address on your account and we will send a 6-digit code.</p>
        <p class="mt-sm text-sm text-text-secondary">If your account has no confirmed email address, a code cannot be sent. Contact us on WhatsApp and we will help.</p>

        <form method="POST" action="{{ route('auth.forgot.store') }}" novalidate x-data="submitOnce" x-on:submit="start"
              class="mt-2xl space-y-lg rounded border border-border bg-white p-lg">
            @csrf
            <x-field name="email" label="Email address" type="email" autocomplete="email" />
            <x-button>Send code</x-button>
        </form>
        <p class="mt-lg text-sm"><a class="inline-flex min-h-11 items-center text-primary underline" href="{{ route('auth.login') }}">Back to sign in</a></p>
    </section>
@endsection