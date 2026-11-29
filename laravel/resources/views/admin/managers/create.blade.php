@extends('layouts.admin')

@section('title', 'Add Manager')

@section('content')
    <a href="{{ route('admin.managers.index') }}" class="inline-flex min-h-11 items-center text-sm text-primary hover:underline">&larr; Managers</a>
    <h1 class="text-2xl font-bold text-text-primary">Add Manager</h1>
    <p class="mt-sm text-sm text-text-secondary">The Manager must choose their own password the first time they sign in.</p>

    <form method="POST" action="{{ route('admin.managers.store') }}" x-data="submitOnce" x-on:submit="start"
          class="mt-2xl max-w-content rounded border border-border bg-white p-lg">
        @csrf

        <div>
            <label for="user_identifier" class="block text-sm font-medium text-text-primary">User ID</label>
            <input id="user_identifier" name="user_identifier" type="text" value="{{ old('user_identifier') }}" required minlength="3" maxlength="64"
                   autocomplete="off" autocapitalize="none" spellcheck="false"
                   class="mt-xs block min-h-11 w-full rounded border border-border px-md focus:border-primary">
            <p class="mt-xs text-sm text-text-secondary">Letters, numbers, dots, dashes and underscores.</p>
            @error('user_identifier')<p class="mt-xs text-sm text-error">{{ $message }}</p>@enderror
        </div>

        <div class="mt-lg">
            <label for="password" class="block text-sm font-medium text-text-primary">Temporary password</label>
            <input id="password" name="password" type="password" required autocomplete="new-password"
                   class="mt-xs block min-h-11 w-full rounded border border-border px-md focus:border-primary">
            <p class="mt-xs text-sm text-text-secondary">At least {{ config('frabrilike.password.min_length') }} characters, with a letter and a number.</p>
            @error('password')<p class="mt-xs text-sm text-error">{{ $message }}</p>@enderror
        </div>

        <h2 class="mt-2xl text-lg font-semibold text-text-primary">Extra permissions</h2>
        <p class="text-sm text-text-secondary">Managers already have the everyday permissions. Tick any extra ones to grant.</p>
        @include('admin.managers._permission-checklist', ['assignable' => $assignable, 'granted' => []])

        <button type="submit" x-bind:disabled="busy"
                class="mt-2xl inline-flex min-h-11 items-center rounded bg-primary px-lg font-semibold text-white hover:bg-primary-hover active:bg-primary-active disabled:opacity-60">
            Create Manager
        </button>
    </form>
@endsection
