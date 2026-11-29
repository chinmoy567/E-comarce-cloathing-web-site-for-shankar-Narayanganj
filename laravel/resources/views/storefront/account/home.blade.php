@extends('layouts.storefront')

@section('title', 'My account')

@push('seo')
    <meta name="robots" content="noindex, nofollow">
@endpush

@section('content')
    <section class="mx-auto w-full max-w-content px-lg py-3xl">
        <h1 class="text-2xl font-bold text-text-primary">My account</h1>

        @unless ($completeness['complete'])
            <p role="status" class="mt-lg rounded border border-warning bg-white px-lg py-md text-sm text-text-primary">
                Your profile is incomplete. Add your {{ count($completeness['missingFields']) }} missing detail(s) so checkout can use them.
                <a class="inline-flex min-h-11 items-center text-primary underline" href="{{ route('account.profile') }}">Complete profile</a>
            </p>
        @endunless

        <dl class="mt-2xl grid gap-md rounded border border-border bg-white p-lg text-sm sm:grid-cols-2">
            <div><dt class="text-xs font-semibold text-text-secondary">Name</dt><dd class="text-text-primary">{{ $customer->full_name !== '' ? $customer->full_name : 'Not added yet' }}</dd></div>
            <div><dt class="text-xs font-semibold text-text-secondary">Mobile number</dt><dd class="text-text-primary">{{ $customer->phone_number }}</dd></div>
            <div><dt class="text-xs font-semibold text-text-secondary">Email</dt>
                <dd class="text-text-primary">{{ $user->email ?? 'Not added yet' }}@if ($user->email && ! $user->email_verified_at) (not confirmed)@endif</dd></div>
            <div><dt class="text-xs font-semibold text-text-secondary">Member since</dt><dd class="text-text-primary">{{ $customer->created_at->setTimezone('Asia/Dhaka')->format('j F Y') }}</dd></div>
        </dl>

        <div class="mt-2xl grid gap-md">
            <a href="{{ route('account.orders') }}" class="inline-flex min-h-11 w-full items-center justify-center rounded border border-border bg-white px-lg font-semibold text-text-primary hover:bg-surface">My orders</a>
            <a href="{{ route('account.profile') }}" class="inline-flex min-h-11 w-full items-center justify-center rounded border border-border bg-white px-lg font-semibold text-text-primary hover:bg-surface">Profile and delivery address</a>
            <a href="{{ route('account.phone') }}" class="inline-flex min-h-11 w-full items-center justify-center rounded border border-border bg-white px-lg font-semibold text-text-primary hover:bg-surface">Change mobile number</a>
            <a href="{{ route('account.email') }}" class="inline-flex min-h-11 w-full items-center justify-center rounded border border-border bg-white px-lg font-semibold text-text-primary hover:bg-surface">Email address</a>
            <a href="{{ route('account.password.edit') }}" class="inline-flex min-h-11 w-full items-center justify-center rounded border border-border bg-white px-lg font-semibold text-text-primary hover:bg-surface">Change password</a>
            <form method="POST" action="{{ route('auth.logout') }}">
                @csrf
                <button type="submit" class="inline-flex min-h-11 w-full items-center justify-center rounded bg-primary px-lg font-semibold text-white hover:bg-primary-hover">Sign out</button>
            </form>
        </div>
    </section>
@endsection