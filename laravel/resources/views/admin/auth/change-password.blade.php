@extends('layouts.admin')

@section('title', 'Change password')

@section('content')
    <section class="mx-auto w-full max-w-narrow">
        <h1 class="text-2xl font-bold text-text-primary">Change password</h1>
        @if ($forced)
            <p role="alert" class="mt-md rounded border border-warning bg-white px-lg py-md text-sm text-text-primary">
                You must choose a new password before you can use the back office.
            </p>
        @endif
        <p class="mt-sm text-sm text-text-secondary">At least {{ config('frabrilike.password.min_length') }} characters, with a letter and a number.</p>

        <form method="POST" action="{{ route('admin.password.update') }}" x-data="submitOnce" x-on:submit="start"
              class="mt-2xl space-y-lg rounded border border-border bg-white p-lg">
            @csrf

            @foreach ([
                ['current_password', 'Current password', 'current-password'],
                ['new_password', 'New password', 'new-password'],
                ['new_password_confirmation', 'Confirm new password', 'new-password'],
            ] as [$field, $label, $autocomplete])
                <div>
                    <label for="{{ $field }}" class="block text-sm font-medium text-text-primary">{{ $label }}</label>
                    <input id="{{ $field }}" name="{{ $field }}" type="password" autocomplete="{{ $autocomplete }}" required
                           class="mt-xs block min-h-11 w-full rounded border border-border px-md focus:border-primary">
                    @error($field)<p class="mt-xs text-sm text-error">{{ $message }}</p>@enderror
                </div>
            @endforeach

            <button type="submit" x-bind:disabled="busy"
                    class="inline-flex min-h-11 w-full items-center justify-center rounded bg-primary px-lg font-semibold text-white hover:bg-primary-hover active:bg-primary-active disabled:opacity-60">
                Save new password
            </button>
        </form>
    </section>
@endsection
