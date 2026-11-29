@extends('layouts.storefront')

@section('title', 'Enter your code')

@push('seo')
    <meta name="robots" content="noindex, nofollow">
@endpush

@section('content')
    <section class="mx-auto w-full max-w-narrow px-lg py-3xl">
        <h1 class="text-2xl font-bold text-text-primary">Enter your code</h1>
        <p class="mt-sm text-sm text-text-secondary">Type the 6-digit code from the email. It works once and expires in {{ config('frabrilike.otp.ttl_minutes') }} minutes. Too many wrong tries cancel it.</p>

        <form method="POST" action="{{ route('auth.otp.store') }}" novalidate x-data="submitOnce" x-on:submit="start"
              class="mt-2xl space-y-lg rounded border border-border bg-white p-lg">
            @csrf
            <x-field name="email" label="Email address" type="email" autocomplete="email" />
            <x-field name="code" label="6-digit code" inputmode="numeric" autocomplete="one-time-code" maxlength="6" />
            <x-button>Verify code</x-button>
        </form>
        <p class="mt-lg text-sm"><a class="inline-flex min-h-11 items-center text-primary underline" href="{{ route('auth.forgot') }}">Send a new code</a></p>
    </section>
@endsection