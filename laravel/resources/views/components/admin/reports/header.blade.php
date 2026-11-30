{{-- Report title, freshness line and export control (spec 20). Props: title, meta (ReportMeta), exportReport (ReportName), range, rollup (bool). --}}
@props(['title', 'meta', 'exportReport' => null, 'range', 'rollup' => false])
@php
    $at = fn (?string $iso) => $iso ? \Carbon\CarbonImmutable::parse($iso)->setTimezone('Asia/Dhaka')->format('d M Y, g:i a') : null;
@endphp
<div class="mt-2xl flex flex-wrap items-start justify-between gap-md">
    <div>
        <h2 class="text-xl font-bold text-text-primary">{{ $title }}</h2>
        <p class="mt-xs text-sm text-text-secondary" data-testid="freshness">
            Computed {{ $at($meta['computedAt']) }} (Asia/Dhaka).
            @if ($rollup)
                @if ($meta['rollupRefreshedAt'])
                    Trend data refreshed {{ $at($meta['rollupRefreshedAt']) }}.
                @else
                    Trend data has not been refreshed for this range yet.
                @endif
            @endif
        </p>
    </div>
    @if ($exportReport)
        <x-admin.reports.export-button :report="$exportReport->value" :from="$range->from" :to="$range->to" />
    @endif
</div>
