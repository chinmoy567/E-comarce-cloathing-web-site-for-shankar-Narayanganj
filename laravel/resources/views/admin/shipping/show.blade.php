@extends('layouts.admin')

@section('title', 'Zone '.$zone->name)

@section('content')
    @php
        $tz = config('site.timezone', 'Asia/Dhaka');
        $current = $rate ? \App\Support\ShippingText::rate($rate) : 'No rate set';
    @endphp

    <a href="{{ route('admin.shipping.index') }}" class="inline-flex min-h-11 items-center text-sm text-primary hover:underline">&larr; Shipping</a>
    <div class="flex flex-wrap items-center gap-md">
        <h1 class="text-2xl font-bold text-text-primary">{{ $zone->name }}</h1>
        @if ($zone->is_default)
            <span class="inline-block rounded border border-primary px-sm py-xs text-xs font-semibold text-primary" data-default>Default (fallback)</span>
        @endif
    </div>
    <p class="mt-xs text-sm text-text-secondary">Code {{ $zone->code }}. Current rate: <span data-rate class="font-semibold text-text-primary">{{ $current }}</span></p>

    <section aria-labelledby="rate-heading" class="mt-lg rounded border border-border bg-white p-lg">
        <h2 id="rate-heading" class="text-lg font-bold text-text-primary">Change the rate</h2>
        <form method="POST" action="{{ route('admin.shipping.rates.store', $zone->id) }}" x-data="confirmRate" data-current="{{ $current }}" x-on:submit.prevent="ask" x-on:keydown.escape.window="close" class="mt-md">
            @csrf
            @include('admin.shipping._rate_fields', ['prefix' => '', 'current' => $rate])
            <div class="mt-md md:w-56"><x-button type="submit">Review change</x-button></div>

            <div x-show="shown" x-cloak role="dialog" aria-modal="true" aria-labelledby="confirm-title" x-on:keydown.tab="trap"
                 class="fixed inset-0 z-50 flex items-center justify-center bg-[rgba(0,0,0,0.5)] p-lg">
                <div class="w-full max-w-[28rem] rounded bg-white p-lg shadow-lg">
                    <h3 id="confirm-title" class="text-lg font-bold text-text-primary">Apply new rate?</h3>
                    <p class="mt-sm text-sm text-text-secondary">Now: <span class="font-semibold text-text-primary" x-text="currentText"></span></p>
                    <p class="text-sm text-text-secondary">New: <span class="font-semibold text-text-primary" x-text="nextText"></span></p>
                    <p class="mt-md text-sm text-text-primary">This changes what customers are charged from now on. Existing orders are not affected.</p>
                    <div class="mt-lg flex flex-wrap justify-end gap-sm">
                        <button type="button" x-ref="cancel" x-on:click="close" class="inline-flex min-h-11 items-center rounded border border-border bg-white px-lg font-semibold text-text-primary hover:bg-surface">Cancel</button>
                        <button type="button" x-ref="confirm" x-bind:disabled="busy" x-on:click="confirm" class="inline-flex min-h-11 items-center rounded bg-primary px-lg font-semibold text-white hover:bg-primary-hover disabled:opacity-60">Apply new rate</button>
                    </div>
                </div>
            </div>
        </form>
    </section>

    <section aria-labelledby="zone-heading" class="mt-lg rounded border border-border bg-white p-lg">
        <h2 id="zone-heading" class="text-lg font-bold text-text-primary">Zone details</h2>
        @if ($zone->is_default)
            <p class="mt-xs text-sm text-text-secondary">This is the default zone: it is used for every district that is not listed in another zone.</p>
        @endif
        <form method="POST" action="{{ route('admin.shipping.update', $zone->id) }}" x-data="submitOnce" x-on:submit="start" class="mt-md grid gap-md md:grid-cols-2">
            @csrf @method('PATCH')
            <x-field name="name" label="Name" maxlength="80" :value="$zone->name" hint="Shown to customers at checkout." />
            <x-field name="sort_order" label="Display order" type="number" :required="false" inputmode="numeric" maxlength="5" :value="$zone->sort_order" />
            @include('admin.shipping._district_rows', ['districts' => $districts])
            <div class="md:col-span-2 md:w-48"><x-button>Save zone</x-button></div>
        </form>
    </section>

    @unless ($zone->is_default)
        <section aria-labelledby="default-heading" class="mt-lg rounded border border-border bg-white p-lg">
            <h2 id="default-heading" class="text-lg font-bold text-text-primary">Make this the default zone</h2>
            <p class="mt-xs text-sm text-text-secondary">The default zone is charged for every district that no zone lists. Only one zone is the default; the current one stops being it.</p>
            <form method="POST" action="{{ route('admin.shipping.default', $zone->id) }}" x-data="submitOnce" x-on:submit="start" class="mt-md md:w-64">
                @csrf
                <x-button>Make default</x-button>
            </form>
        </section>
    @endunless

    <section aria-labelledby="history-heading" class="mt-lg">
        <h2 id="history-heading" class="text-lg font-bold text-text-primary">Rate history</h2>
        <div class="mt-md overflow-x-auto rounded border border-border bg-white">
            <table class="w-full text-left text-sm">
                <thead class="border-b border-border text-text-secondary">
                    <tr>
                        <th scope="col" class="px-lg py-md">Rate</th>
                        <th scope="col" class="px-lg py-md">Effective from</th>
                        <th scope="col" class="px-lg py-md">Set by</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($rates as $row)
                        <tr class="border-b border-border last:border-0" data-testid="rate-row">
                            <td class="px-lg py-md text-text-primary">{{ \App\Support\ShippingText::rate($row) }}</td>
                            <td class="whitespace-nowrap px-lg py-md text-text-secondary">{{ $row->effective_from->setTimezone($tz)->format('j M Y, g:i a') }}</td>
                            <td class="px-lg py-md text-text-secondary">{{ $row->created_by_identifier ?? 'System' }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
        <div class="mt-lg">{{ $rates->links() }}</div>
    </section>
@endsection
