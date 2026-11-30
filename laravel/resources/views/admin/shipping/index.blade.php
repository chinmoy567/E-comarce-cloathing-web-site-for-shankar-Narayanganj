@extends('layouts.admin')

@section('title', 'Shipping')

@section('content')
    @php($tz = config('site.timezone', 'Asia/Dhaka'))

    <div class="flex flex-wrap items-center justify-between gap-md">
        <h1 class="text-2xl font-bold text-text-primary">Shipping</h1>
        <a href="{{ route('admin.shipping.create') }}" class="inline-flex min-h-11 items-center rounded bg-primary px-lg font-semibold text-white hover:bg-primary-hover">Add zone</a>
    </div>
    <p class="mt-xs text-sm text-text-secondary">What customers are charged for delivery, by district. Rates are kept as history: a new rate replaces the current one for new orders and never changes an order already placed.</p>

    @if (! collect($zones)->contains(fn ($z) => $z['zone']->is_default))
        <p role="alert" class="mt-lg rounded border-2 border-error bg-white px-lg py-md text-sm text-error">No default zone is set. Choose one below, or checkout will refuse to price orders for districts that are not listed.</p>
    @endif

    @if ($zones === [])
        <p class="mt-2xl rounded border border-border bg-white p-lg text-text-secondary">No shipping zones are configured.</p>
    @else
        <div class="mt-lg grid gap-md lg:grid-cols-2">
            @foreach ($zones as $entry)
                @php($zone = $entry['zone'])
                <section aria-label="{{ $zone->name }}" class="rounded border border-border bg-white p-lg" data-testid="zone-card">
                    <div class="flex flex-wrap items-center gap-sm">
                        <h2 class="text-lg font-bold text-text-primary">{{ $zone->name }}</h2>
                        @if ($zone->is_default)
                            <span class="inline-block rounded border border-primary px-sm py-xs text-xs font-semibold text-primary" data-default>Default (fallback)</span>
                        @endif
                    </div>
                    <p class="mt-sm text-base font-semibold text-text-primary" data-rate>{{ \App\Support\ShippingText::rate($entry['rate']) }}</p>
                    @if ($entry['rate'])
                        <p class="text-xs text-text-secondary">Effective {{ $entry['rate']->effective_from->setTimezone($tz)->format('j M Y') }}</p>
                    @endif

                    @if ($zone->is_default && $entry['districts'] === [])
                        <p class="mt-sm text-sm text-text-secondary">Used when no district matches.</p>
                    @else
                        <ul class="mt-sm flex flex-wrap gap-xs" aria-label="Districts">
                            @forelse ($entry['districts'] as $d)
                                <li class="rounded border border-border px-sm py-xs text-xs text-text-primary">{{ $d['district'] }}{{ $d['metro_only'] ? ' (metro only)' : '' }}</li>
                            @empty
                                <li class="text-sm text-text-secondary">No districts yet.</li>
                            @endforelse
                        </ul>
                    @endif

                    <div class="mt-md">
                        <a href="{{ route('admin.shipping.show', $zone->id) }}" class="inline-flex min-h-11 items-center rounded border border-border bg-white px-lg font-semibold text-text-primary hover:bg-surface">Edit zone and rate</a>
                    </div>
                </section>
            @endforeach
        </div>
    @endif

    <section aria-labelledby="unmatched" class="mt-2xl">
        <h2 id="unmatched" class="text-lg font-bold text-text-primary">Districts charged the default rate</h2>
        <p class="mt-xs text-sm text-text-secondary">Orders placed to these districts were charged the default zone's rate because no zone lists them. If one is a misspelling or a real district, add it to a zone and it leaves this list.</p>

        @if ($unmatched->isEmpty())
            <p class="mt-md rounded border border-border bg-white p-lg text-text-secondary" data-testid="unmatched-empty">No unmatched districts.</p>
        @else
            <div class="mt-md overflow-x-auto rounded border border-border bg-white">
                <table class="w-full text-left text-sm">
                    <thead class="border-b border-border text-text-secondary">
                        <tr>
                            <th scope="col" class="px-lg py-md">District as typed</th>
                            <th scope="col" class="px-lg py-md">Orders</th>
                            <th scope="col" class="px-lg py-md">First seen</th>
                            <th scope="col" class="px-lg py-md">Last seen</th>
                            <th scope="col" class="px-lg py-md">Add to a zone</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($unmatched as $row)
                            <tr class="border-b border-border align-top last:border-0" data-testid="unmatched-row">
                                <td class="px-lg py-md font-semibold text-text-primary">{{ $row->district_text }}</td>
                                <td class="px-lg py-md text-text-primary">{{ $row->occurrences }}</td>
                                <td class="whitespace-nowrap px-lg py-md text-text-secondary">{{ \Illuminate\Support\Carbon::parse($row->first_seen_at, 'UTC')->setTimezone($tz)->format('j M Y') }}</td>
                                <td class="whitespace-nowrap px-lg py-md text-text-secondary">{{ \Illuminate\Support\Carbon::parse($row->last_seen_at, 'UTC')->setTimezone($tz)->format('j M Y') }}</td>
                                <td class="px-lg py-md">
                                    <form method="POST" action="{{ route('admin.shipping.unmatched.assign') }}" class="flex flex-wrap items-center gap-sm">
                                        @csrf
                                        <input type="hidden" name="district" value="{{ $row->district_text }}">
                                        <label for="zone-{{ $loop->index }}" class="sr-only">Zone for {{ $row->district_text }}</label>
                                        <select id="zone-{{ $loop->index }}" name="zone_id" required class="min-h-11 rounded border border-border bg-white px-md">
                                            @foreach ($zones as $entry)
                                                <option value="{{ $entry['zone']->id }}">{{ $entry['zone']->name }}</option>
                                            @endforeach
                                        </select>
                                        <label class="inline-flex min-h-11 items-center gap-sm text-xs text-text-primary">
                                            <input type="hidden" name="metro_only" value="0"><input type="checkbox" name="metro_only" value="1" class="size-5"> Metro only
                                        </label>
                                        <button type="submit" class="inline-flex min-h-11 items-center rounded border border-primary px-lg font-semibold text-primary hover:bg-surface">Add</button>
                                    </form>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            <div class="mt-lg">{{ $unmatched->links() }}</div>
        @endif
    </section>
@endsection
