@extends('layouts.admin')

@section('title', 'Sign in')

@section('content')
    <section class="mx-auto w-full max-w-narrow">
        <h1 class="text-2xl font-bold text-text-primary">Sign in</h1>
        <p class="mt-sm text-sm text-text-secondary">Back office for {{ config('site.name') }} staff.</p>

        <form method="POST" action="{{ route('admin.login.store') }}" x-data="{{ isset($retryAfter) ? 'rateLimited' : 'submitOnce' }}" x-on:submit="start"
              @isset($retryAfter) data-retry-after="{{ (int) $retryAfter }}" @endisset
              class="mt-2xl space-y-lg rounded border border-border bg-white p-lg">
            @csrf

            @error('credentials')
                <p role="alert" class="rounded border border-error px-md py-sm text-sm text-error">{{ $message }}</p>
            @enderror

            <div>
                <label for="user_identifier" class="block text-sm font-medium text-text-primary">User ID</label>
                <input id="user_identifier" name="user_identifier" type="text" value="{{ old('user_identifier') }}"
                       autocomplete="username" autocapitalize="none" spellcheck="false" required maxlength="64"
                       class="mt-xs block min-h-11 w-full rounded border border-border px-md focus:border-primary">
                @error('user_identifier')<p class="mt-xs text-sm text-error">{{ $message }}</p>@enderror
            </div>

            <div>
                <label for="password" class="block text-sm font-medium text-text-primary">Password</label>
                <input id="password" name="password" type="password" autocomplete="current-password" required
                       class="mt-xs block min-h-11 w-full rounded border border-border px-md focus:border-primary">
                @error('password')<p class="mt-xs text-sm text-error">{{ $message }}</p>@enderror
            </div>

            @isset($retryAfter)
                <p class="text-sm text-text-secondary" x-show="locked" aria-live="polite">You can try again in <span x-text="label"></span>.</p>
            @endisset

            <button type="submit" x-bind:disabled="{{ isset($retryAfter) ? 'blocked' : 'busy' }}"
                    class="inline-flex min-h-11 w-full items-center justify-center rounded bg-primary px-lg font-semibold text-white hover:bg-primary-hover active:bg-primary-active disabled:opacity-60">
                Sign in
            </button>
        </form>
    </section>
@endsection
