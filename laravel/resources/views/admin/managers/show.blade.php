@extends('layouts.admin')

@section('title', $manager->user_identifier)

@section('content')
    <a href="{{ route('admin.managers.index') }}" class="inline-flex min-h-11 items-center text-sm text-primary hover:underline">&larr; Managers</a>
    <div class="flex flex-wrap items-center gap-md">
        <h1 class="text-2xl font-bold text-text-primary">{{ $manager->user_identifier }}</h1>
        <span class="rounded border px-sm py-xs text-sm {{ $manager->is_active ? 'border-accent text-accent' : 'border-error text-error' }}">{{ $manager->is_active ? 'Active' : 'Deactivated' }}</span>
    </div>
    <p class="mt-xs text-sm text-text-secondary">
        Added {{ $manager->created_at->setTimezone(config('site.timezone', 'Asia/Dhaka'))->format('j M Y, g:i a') }}
        @if ($manager->last_login_at) &middot; last signed in {{ $manager->last_login_at->setTimezone(config('site.timezone', 'Asia/Dhaka'))->format('j M Y, g:i a') }} @endif
    </p>

    @error('delete')<p role="alert" class="mt-lg rounded border border-error bg-white px-lg py-md text-sm text-error">{{ $message }}</p>@enderror

    <div class="mt-2xl grid gap-lg lg:grid-cols-2">
        @can('user.manager.update')
            <section class="rounded border border-border bg-white p-lg">
                <h2 class="text-lg font-semibold text-text-primary">Account</h2>
                <form method="POST" action="{{ route('admin.managers.update', $manager->id) }}" x-data="submitOnce" x-on:submit="start" class="mt-md">
                    @csrf
                    @method('PATCH')
                    <label for="user_identifier" class="block text-sm font-medium text-text-primary">User ID</label>
                    <input id="user_identifier" name="user_identifier" type="text" value="{{ old('user_identifier', $manager->user_identifier) }}" required minlength="3" maxlength="64"
                           autocomplete="off" autocapitalize="none" spellcheck="false"
                           class="mt-xs block min-h-11 w-full rounded border border-border px-md focus:border-primary">
                    @error('user_identifier')<p class="mt-xs text-sm text-error">{{ $message }}</p>@enderror

                    <label for="password" class="mt-lg block text-sm font-medium text-text-primary">New temporary password (optional)</label>
                    <input id="password" name="password" type="password" autocomplete="new-password"
                           class="mt-xs block min-h-11 w-full rounded border border-border px-md focus:border-primary">
                    <p class="mt-xs text-sm text-text-secondary">Setting one signs the Manager out everywhere and makes them choose a new password.</p>
                    @error('password')<p class="mt-xs text-sm text-error">{{ $message }}</p>@enderror

                    <button type="submit" x-bind:disabled="busy" class="mt-lg inline-flex min-h-11 items-center rounded bg-primary px-lg font-semibold text-white hover:bg-primary-hover active:bg-primary-active disabled:opacity-60">Save account</button>
                </form>

                <div class="mt-2xl flex flex-wrap gap-md border-t border-border pt-lg">
                    <form method="POST" action="{{ route($manager->is_active ? 'admin.managers.deactivate' : 'admin.managers.reactivate', $manager->id) }}">
                        @csrf
                        <button type="submit" class="inline-flex min-h-11 items-center rounded border border-border px-lg font-semibold text-text-primary hover:border-primary">
                            {{ $manager->is_active ? 'Deactivate' : 'Reactivate' }}
                        </button>
                    </form>
                    @can('user.manager.delete')
                        <form method="POST" action="{{ route('admin.managers.destroy', $manager->id) }}" x-data="confirmFirst" x-on:submit="ask">
                            @csrf
                            @method('DELETE')
                            <button type="submit" class="inline-flex min-h-11 items-center rounded border border-error px-lg font-semibold text-error hover:bg-error hover:text-white">Delete</button>
                        </form>
                    @endcan
                </div>
                <p class="mt-sm text-sm text-text-secondary">Deactivating keeps the Manager's history. Delete only an account that was never used.</p>
            </section>
        @endcan

        @can('permission.assign')
            <section class="rounded border border-border bg-white p-lg">
                <h2 class="text-lg font-semibold text-text-primary">Extra permissions</h2>
                <form method="POST" action="{{ route('admin.managers.permissions', $manager->id) }}" x-data="submitOnce" x-on:submit="start">
                    @csrf
                    @method('PUT')
                    @include('admin.managers._permission-checklist', ['assignable' => $assignable, 'granted' => $granted])
                    <button type="submit" x-bind:disabled="busy" class="mt-lg inline-flex min-h-11 items-center rounded bg-primary px-lg font-semibold text-white hover:bg-primary-hover active:bg-primary-active disabled:opacity-60">Save permissions</button>
                </form>
            </section>
        @endcan
    </div>
@endsection
