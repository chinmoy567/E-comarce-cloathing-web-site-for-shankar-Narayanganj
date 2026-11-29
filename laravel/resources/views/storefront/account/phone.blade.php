@extends('layouts.storefront')

@section('title', 'Change mobile number')

@push('seo')
    <meta name="robots" content="noindex, nofollow">
@endpush

@section('content')
    <section class="mx-auto w-full max-w-narrow px-lg py-3xl">
        @include('storefront.account._nav')
        <h1 class="text-2xl font-bold text-text-primary">Change mobile number</h1>
        <p class="mt-sm text-sm text-text-secondary">Your current number is {{ $customer->phone_number }}. We confirm the change with your password and a code sent to your confirmed email address.</p>

        @if (! $user->email || ! $user->email_verified_at)
            <p role="alert" class="mt-lg rounded border border-warning bg-white px-lg py-md text-sm text-text-primary">
                You have no confirmed email address, so this cannot be done here.
                <a class="inline-flex min-h-11 items-center text-primary underline" href="{{ route('account.email') }}">Add and confirm an email</a>
                or contact us on WhatsApp and our team will change it for you.
            </p>
        @else
            <form method="POST" action="{{ route('account.phone.request') }}" novalidate x-data="submitOnce" x-on:submit="start"
                  class="mt-2xl space-y-lg rounded border border-border bg-white p-lg">
                @csrf
                <h2 class="text-lg font-semibold text-text-primary">Step 1: send a code</h2>
                <x-field name="phone_number" label="New mobile number" type="tel" inputmode="numeric" autocomplete="off" maxlength="32" />
                <x-field name="current_password" label="Current password" type="password" autocomplete="current-password" />
                <x-button>Email me a code</x-button>
            </form>

            <form method="POST" action="{{ route('account.phone.confirm') }}" novalidate x-data="submitOnce" x-on:submit="start"
                  class="mt-2xl space-y-lg rounded border border-border bg-white p-lg">
                @csrf
                <h2 class="text-lg font-semibold text-text-primary">Step 2: confirm</h2>
                <x-field name="phone_number" label="New mobile number" type="tel" inputmode="numeric" autocomplete="off" maxlength="32" />
                <x-field name="code" label="6-digit code" inputmode="numeric" autocomplete="one-time-code" maxlength="6" />
                <x-field name="current_password" label="Current password" type="password" autocomplete="current-password" />
                <x-button>Change number</x-button>
            </form>
        @endif
    </section>
@endsection