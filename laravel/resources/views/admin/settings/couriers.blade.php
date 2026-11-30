@extends('layouts.admin')

@section('title', 'Courier settings')

@section('content')
    @if ($errors->any())
        <ul role="alert" class="mb-lg list-disc rounded border-2 border-error bg-white py-md pl-2xl pr-lg text-sm text-error">
            @foreach ($errors->all() as $message) <li>{{ $message }}</li> @endforeach
        </ul>
    @endif

    <h1 class="text-2xl font-bold text-text-primary">Courier settings</h1>
    <p class="mt-xs text-sm text-text-secondary">Which couriers staff can choose when creating a shipment. API keys and passwords are not entered here: they are set on the server, so this page can only show whether they are present.</p>

    @if ($couriers === [])
        <p class="mt-lg rounded border border-border bg-white p-lg text-text-secondary">No couriers are registered.</p>
    @else
        <div class="mt-lg grid gap-md lg:grid-cols-2">
            @foreach ($couriers as $courier)
                <section aria-labelledby="courier-{{ $courier['code'] }}" class="rounded border border-border bg-white p-lg" data-testid="courier-card" data-courier="{{ $courier['code'] }}">
                    <h2 id="courier-{{ $courier['code'] }}" class="text-lg font-bold text-text-primary">{{ $courier['name'] }}</h2>
                    <p class="mt-xs text-sm" data-testid="credentials-state">
                        Credentials: <span class="font-semibold {{ $courier['credentialsConfigured'] ? 'text-text-primary' : 'text-error' }}">{{ $courier['credentialsConfigured'] ? 'Configured' : 'Not configured' }}</span>
                    </p>
                    <p class="mt-xs text-xs text-text-secondary">
                        {{ $courier['supportsCancel'] ? 'Can cancel a parcel.' : 'Cannot cancel a parcel through its API.' }}
                        {{ $courier['supportsTracking'] ? 'Tracking supported.' : 'No tracking.' }}
                    </p>

                    <form method="POST" action="{{ route('admin.courier-config.update', $courier['code']) }}" x-data="submitOnce" x-on:submit="start" class="mt-md space-y-md">
                        @csrf @method('PATCH')
                        <input type="hidden" name="isEnabled" value="0">
                        <label class="flex min-h-12 cursor-pointer items-center gap-sm text-text-primary">
                            <input type="checkbox" name="isEnabled" value="1" @checked($courier['isEnabled']) class="size-5">
                            <span>Available for new shipments</span>
                        </label>
                        <p class="-mt-sm text-xs text-text-secondary">Orders already using this courier are not affected; it will no longer be offered for new shipments.</p>

                        <div>
                            <label for="order-{{ $courier['code'] }}" class="block text-xs font-semibold text-text-primary">Display order</label>
                            <input id="order-{{ $courier['code'] }}" name="displayOrder" type="number" inputmode="numeric" min="0" max="10000" value="{{ $courier['displayOrder'] }}"
                                   class="mt-xs block min-h-12 w-full rounded border border-border px-md text-base sm:w-40 focus:border-2 focus:border-primary focus:outline-none">
                        </div>

                        <div>
                            <label for="track-{{ $courier['code'] }}" class="block text-xs font-semibold text-text-primary">Tracking link</label>
                            <input id="track-{{ $courier['code'] }}" name="trackingUrlTemplate" type="text" maxlength="500" value="{{ $courier['trackingUrlTemplate'] }}" placeholder="https://courier.example/track/{trackingId}"
                                   class="mt-xs block min-h-12 w-full rounded border border-border px-md text-base focus:border-2 focus:border-primary focus:outline-none">
                            <p class="mt-xs text-xs text-text-secondary">Optional. Starts with https:// and contains {trackingId} once.</p>
                        </div>

                        @foreach ($courier['configSchema'] as $field)
                            <div>
                                <label for="cfg-{{ $courier['code'] }}-{{ $field['key'] }}" class="block text-xs font-semibold text-text-primary">{{ $field['label'] }}</label>
                                <input id="cfg-{{ $courier['code'] }}-{{ $field['key'] }}" name="config[{{ $field['key'] }}]" type="{{ $field['type'] === 'number' ? 'number' : 'text' }}"
                                       value="{{ $courier['config'][$field['key']] ?? '' }}" class="mt-xs block min-h-12 w-full rounded border border-border px-md text-base">
                            </div>
                        @endforeach
                        @if ($courier['configSchema'] !== [])
                            <p class="text-xs text-text-secondary">Do not enter API keys, secrets or passwords here. Credentials are configured on the server.</p>
                        @endif

                        <div class="sm:w-48"><x-button type="submit">Save</x-button></div>
                    </form>
                </section>
            @endforeach
        </div>
    @endif
@endsection
