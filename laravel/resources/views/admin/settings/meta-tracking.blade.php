@extends('layouts.admin')

@section('title', 'Meta Tracking')

@php
    $input = 'mt-xs block min-h-12 w-full rounded border border-border px-md text-base focus:border-2 focus:border-primary focus:outline-none';
@endphp

@section('content')
    @if ($errors->any())
        <ul role="alert" class="mb-lg list-disc rounded border-2 border-error bg-white py-md pl-2xl pr-lg text-sm text-error">
            @foreach ($errors->all() as $message) <li>{{ $message }}</li> @endforeach
        </ul>
    @endif

    <h1 class="text-2xl font-bold text-text-primary">Meta Tracking</h1>
    <p class="mt-xs text-sm text-text-secondary">Add the Meta Pixel and Conversions API token for the store. Visitors' browsers report page views through the Pixel, and the server reports the same events and every confirmed order through the Conversions API. The access token is saved encrypted and is never shown again.</p>

    @if ($usingEnvFallback)
        <p class="mt-lg rounded border border-border bg-white p-lg text-sm text-text-secondary" data-testid="env-fallback">
            No pixel has been added here yet.
            @if ($envFallbackConfigured)
                The pixel set on the server is being used for now. Adding a pixel below replaces it.
            @else
                Nothing is being sent to Meta.
            @endif
        </p>
    @endif

    <div class="mt-lg grid gap-md lg:grid-cols-2">
        @foreach ($pixels as $pixel)
            <section aria-labelledby="pixel-{{ $pixel['id'] }}" class="rounded border border-border bg-white p-lg" data-testid="pixel-card" data-pixel="{{ $pixel['pixelId'] }}">
                <h2 id="pixel-{{ $pixel['id'] }}" class="text-lg font-bold text-text-primary">{{ $pixel['label'] }}</h2>
                <p class="mt-xs font-mono text-sm text-text-secondary">{{ $pixel['pixelId'] }}</p>
                <p class="mt-xs text-sm" data-testid="token-state">Access token: <span class="font-semibold">Saved</span></p>
                <p class="mt-xs text-sm font-semibold {{ $pixel['isEnabled'] ? 'text-text-primary' : 'text-error' }}">{{ $pixel['isEnabled'] ? 'Sending events' : 'Turned off' }}</p>
                @if ($pixel['lastEvent'])
                    <p class="mt-xs text-xs text-text-secondary" data-testid="last-event">
                        Last server event: {{ $pixel['lastEvent']['eventName'] }}, {{ strtolower($pixel['lastEvent']['status']) }}
                        @if ($pixel['lastEvent']['httpStatus']) (HTTP {{ $pixel['lastEvent']['httpStatus'] }}) @endif
                        on {{ $pixel['lastEvent']['sentAt']->timezone('Asia/Dhaka')->format('d M Y, h:i A') }}.
                    </p>
                    @if ($pixel['lastEvent']['status'] === 'FAILED' && $pixel['lastEvent']['errorMessage'])
                        <p class="mt-xs text-xs text-error">{{ \Illuminate\Support\Str::limit($pixel['lastEvent']['errorMessage'], 200) }}</p>
                    @endif
                @else
                    <p class="mt-xs text-xs text-text-secondary">No server event sent yet.</p>
                @endif

                <form method="POST" action="{{ route('admin.meta-tracking.update', $pixel['id']) }}" x-data="submitOnce" x-on:submit="start" class="mt-md space-y-md">
                    @csrf @method('PATCH')
                    <input type="hidden" name="isEnabled" value="0">
                    <label class="flex min-h-12 cursor-pointer items-center gap-sm text-text-primary">
                        <input type="checkbox" name="isEnabled" value="1" @checked($pixel['isEnabled']) class="size-5">
                        <span>Send events to this pixel</span>
                    </label>
                    <div>
                        <label for="label-{{ $pixel['id'] }}" class="block text-xs font-semibold text-text-primary">Name</label>
                        <input id="label-{{ $pixel['id'] }}" name="label" type="text" maxlength="80" required value="{{ $pixel['label'] }}" class="{{ $input }}">
                    </div>
                    <div>
                        <label for="code-{{ $pixel['id'] }}" class="block text-xs font-semibold text-text-primary">Test event code</label>
                        <input id="code-{{ $pixel['id'] }}" name="testEventCode" type="text" maxlength="64" value="{{ $pixel['testEventCode'] }}" placeholder="TEST12345" autocomplete="off" class="{{ $input }}">
                        <p class="mt-xs text-xs text-text-secondary">From Events Manager, Test events. While a code is set, events appear only in the Test events tab and are not counted. Clear it before going live.</p>
                    </div>
                    <div>
                        <label for="token-{{ $pixel['id'] }}" class="block text-xs font-semibold text-text-primary">Replace access token</label>
                        <input id="token-{{ $pixel['id'] }}" name="accessToken" type="password" autocomplete="off" maxlength="1024" placeholder="Leave empty to keep the saved token" class="{{ $input }}">
                    </div>
                    <div class="sm:w-48"><x-button type="submit">Save</x-button></div>
                </form>

                <div class="mt-md flex flex-wrap gap-md">
                    <form method="POST" action="{{ route('admin.meta-tracking.test', $pixel['id']) }}" x-data="submitOnce" x-on:submit="start">
                        @csrf
                        <button type="submit" x-bind:disabled="busy" class="inline-flex min-h-11 items-center rounded border border-primary px-lg font-semibold text-primary hover:bg-primary hover:text-white disabled:opacity-60">Send test event</button>
                    </form>
                    <form method="POST" action="{{ route('admin.meta-tracking.destroy', $pixel['id']) }}" x-data="confirmFirst" x-on:submit="ask" data-confirm="Remove {{ $pixel['label'] }}? Events will stop going to this pixel.">
                        @csrf @method('DELETE')
                        <button type="submit" class="inline-flex min-h-11 items-center rounded border border-error px-lg font-semibold text-error hover:bg-error hover:text-white">Remove</button>
                    </form>
                </div>
            </section>
        @endforeach

        <section aria-labelledby="add-pixel" class="rounded border border-border bg-white p-lg" data-testid="add-pixel">
            <h2 id="add-pixel" class="text-lg font-bold text-text-primary">Add a pixel</h2>
            <form method="POST" action="{{ route('admin.meta-tracking.store') }}" x-data="submitOnce" x-on:submit="start" class="mt-md space-y-md">
                @csrf
                <div>
                    <label for="new-label" class="block text-xs font-semibold text-text-primary">Name</label>
                    <input id="new-label" name="label" type="text" maxlength="80" required value="{{ old('label') }}" placeholder="Main pixel" class="{{ $input }}">
                </div>
                <div>
                    <label for="new-pixel" class="block text-xs font-semibold text-text-primary">Pixel ID</label>
                    <input id="new-pixel" name="pixelId" type="text" inputmode="numeric" required value="{{ old('pixelId') }}" autocomplete="off" class="{{ $input }} font-mono">
                    <p class="mt-xs text-xs text-text-secondary">The number shown for the pixel in Meta Events Manager.</p>
                </div>
                <div>
                    <label for="new-token" class="block text-xs font-semibold text-text-primary">Conversions API access token</label>
                    <input id="new-token" name="accessToken" type="password" required maxlength="1024" autocomplete="off" class="{{ $input }}">
                    <p class="mt-xs text-xs text-text-secondary">Events Manager, Settings, Conversions API, Generate access token. It is encrypted when saved and cannot be read back.</p>
                </div>
                <div>
                    <label for="new-code" class="block text-xs font-semibold text-text-primary">Test event code (optional)</label>
                    <input id="new-code" name="testEventCode" type="text" maxlength="64" value="{{ old('testEventCode') }}" placeholder="TEST12345" autocomplete="off" class="{{ $input }}">
                </div>
                <input type="hidden" name="isEnabled" value="0">
                <label class="flex min-h-12 cursor-pointer items-center gap-sm text-text-primary">
                    <input type="checkbox" name="isEnabled" value="1" checked class="size-5">
                    <span>Send events to this pixel</span>
                </label>
                <div class="sm:w-48"><x-button type="submit">Add pixel</x-button></div>
            </form>
        </section>
    </div>
@endsection
