{{--
    The report group tabs and the shared range selector (spec 20). The range lives in the query string, so the tabs keep it and
    a refresh, Back or a shared link restores the view. Presets are Asia/Dhaka calendar days computed on the server.
    Needs: $tab, $range, $presets, $showGranularity, $granularity, $rangeError, $maxRangeDays.
--}}
@php
    $tabs = ['sales' => 'Sales', 'orders' => 'Orders', 'payments' => 'Payments', 'products' => 'Products', 'customers' => 'Customers', 'shipments' => 'Shipments', 'coupons' => 'Coupons'];
    $keep = ['from' => $range->from, 'to' => $range->to];
    $fmt = fn (string $d) => \Carbon\CarbonImmutable::parse($d)->format('d M Y');
@endphp

<h1 class="text-2xl font-bold text-text-primary">Reports</h1>
<p class="mt-xs text-sm text-text-secondary">Showing {{ $fmt($range->from) }} to {{ $fmt($range->to) }} ({{ $range->days() }} {{ $range->days() === 1 ? 'day' : 'days' }}, Asia/Dhaka). Read-only figures from the order records.</p>

<nav aria-label="Report groups" class="mt-lg overflow-x-auto border-b border-border">
    <ul class="flex min-w-max gap-lg" role="tablist">
        @foreach ($tabs as $key => $label)
            <li role="presentation">
                <a href="{{ route('admin.reports.'.$key, $keep) }}" role="tab" @if ($tab === $key) aria-current="page" aria-selected="true" @else aria-selected="false" @endif
                   class="inline-flex min-h-11 items-center border-b-2 px-xs text-sm {{ $tab === $key ? 'border-primary font-semibold text-text-primary' : 'border-transparent text-text-secondary hover:text-text-primary' }}">{{ $label }}</a>
            </li>
        @endforeach
    </ul>
</nav>

<section aria-label="Date range" class="mt-lg">
    <ul class="flex gap-sm overflow-x-auto pb-xs" aria-label="Range presets">
        @foreach ($presets as $label => $preset)
            @php($active = $preset->from === $range->from && $preset->to === $range->to)
            <li>
                <a href="{{ route('admin.reports.'.$tab, ['from' => $preset->from, 'to' => $preset->to] + ($showGranularity ? ['granularity' => $granularity] : [])) }}"
                   @if ($active) aria-current="true" @endif
                   class="inline-flex min-h-11 items-center whitespace-nowrap rounded border px-lg text-sm {{ $active ? 'border-secondary bg-secondary font-semibold text-white' : 'border-border bg-white text-text-primary hover:bg-surface' }}">{{ $label }}</a>
            </li>
        @endforeach
    </ul>

    <form method="GET" action="{{ route('admin.reports.'.$tab) }}" class="mt-md flex flex-col gap-md md:flex-row md:flex-wrap md:items-end" data-testid="range-form">
        <div>
            <label for="from" class="block text-sm font-medium text-text-primary">From</label>
            <input id="from" name="from" type="date" value="{{ $range->from }}" required class="mt-xs block min-h-11 w-full rounded border border-border px-md text-base focus:border-2 focus:border-primary focus:outline-none">
        </div>
        <div>
            <label for="to" class="block text-sm font-medium text-text-primary">To</label>
            <input id="to" name="to" type="date" value="{{ $range->to }}" required class="mt-xs block min-h-11 w-full rounded border border-border px-md text-base focus:border-2 focus:border-primary focus:outline-none">
        </div>
        @if ($showGranularity)
            <div>
                <label for="granularity" class="block text-sm font-medium text-text-primary">Trend by</label>
                <select id="granularity" name="granularity" class="mt-xs block min-h-11 w-full rounded border border-border bg-white px-md focus:border-primary">
                    @foreach (['day' => 'Day', 'week' => 'Week', 'month' => 'Month'] as $value => $label)
                        <option value="{{ $value }}" @selected($granularity === $value)>{{ $label }}</option>
                    @endforeach
                </select>
            </div>
        @endif
        <button type="submit" class="inline-flex min-h-12 w-full items-center justify-center rounded bg-primary px-lg font-semibold text-white hover:bg-primary-hover active:bg-primary-active md:w-auto">Apply</button>
    </form>
    <p class="mt-xs text-xs text-text-secondary">A range can be up to {{ $maxRangeDays }} days.</p>

    @if ($rangeError)
        <p role="alert" class="mt-md rounded border-2 border-error bg-white px-lg py-md text-sm text-error" data-testid="range-error">{{ $rangeError }}</p>
    @endif
</section>
